<?php

declare(strict_types=1);

namespace WorkBC\Admin\Services;

use WorkBC\Admin\Config\AppConfig;
use WorkBC\Admin\Db\Database;
use WorkBC\Admin\Http\HttpException;
use WorkBC\Admin\Support\DisplayName;
use WorkBC\Admin\Support\ElasticClient;

/** Job postings – port of Jobs/JobSearchController and JobService. */
final class JobService
{
    public const SOURCE_FEDERAL = 1;
    public const SOURCE_EXTERNAL = 2;

    private const SORT_COLUMNS = [
        'title' => 'j."Title"',
        'jobId' => 'j."JobId"',
        'location' => 'l."Label"',
        'datePosted' => 'j."DatePosted"',
        'expireDate' => 'j."ExpireDate"',
        'lastUpdated' => 'j."LastUpdated"',
        'jobSource' => 'j."JobSourceId"',
        'originalSource' => 'j."OriginalSource"',
    ];

    /** External jobs that are actually visible on the job board (passed the indexer's publishable gate). */
    private const VISIBLE_EXTERNAL = '(j."JobSourceId" = 2 AND j."IsActive" = true AND j."ExpireDate" > :now
        AND j."LocationId" <> 0 AND j."NocCodeId2021" IS NOT NULL
        AND COALESCE(j."City", \'\') <> \'\' AND COALESCE(j."Title", \'\') <> \'\' AND COALESCE(j."EmployerName", \'\') <> \'\'
        AND NOT EXISTS (SELECT 1 FROM "ExpiredJobs" e WHERE e."JobId" = j."JobId")
        AND NOT EXISTS (SELECT 1 FROM "DeletedJobs" d WHERE d."JobId" = j."JobId")
        AND EXISTS (SELECT 1 FROM "ImportedJobsWanted" w WHERE w."JobId" = j."JobId" AND w."IsFederalOrWorkBc" = false))';

    private const ACTIVE_FEDERAL = '(j."JobSourceId" = 1 AND j."IsActive" = true AND j."ExpireDate" > :now)';

    public function __construct(
        private readonly Database $db,
        private readonly AppConfig $config,
        private readonly ElasticClient $elastic,
    ) {
    }

    /**
     * @return array{total:int, data:list<array<string,mixed>>}
     */
    public function search(string $search, string $filter, string $sort, string $dir, int $page, int $pageSize): array
    {
        $params = ['now' => Database::now()];
        $searchBy = mb_strtolower(trim($search));

        if ($searchBy !== '') {
            $match = 'j."JobId" LIKE :s OR LOWER(j."ExternalSourceUrl") = :searchBy';
            $params['s'] = self::searchTerm($searchBy);
            $params['searchBy'] = $searchBy;
            if (!self::isUrl($searchBy)) {
                // Plain text is also looked for anywhere in the job title, employer and city.
                $match .= ' OR j."Title" ILIKE :text OR j."EmployerName" ILIKE :text OR j."City" ILIKE :text';
                $params['text'] = '%' . self::escapeLike($searchBy) . '%';
            }
            $where = "j.\"IsActive\" = true AND j.\"ExpireDate\" > :now AND ({$match})";
            if ($filter === 'federal') {
                $where .= ' AND j."JobSourceId" = 1';
            } elseif ($filter === 'external') {
                $where .= ' AND j."JobSourceId" = 2';
            }
        } else {
            $where = match ($filter) {
                'federal' => self::ACTIVE_FEDERAL,
                'external' => self::VISIBLE_EXTERNAL,
                default => '(' . self::ACTIVE_FEDERAL . ' OR ' . self::VISIBLE_EXTERNAL . ')',
            };
        }

        $orderBy = (self::SORT_COLUMNS[$sort] ?? self::SORT_COLUMNS['title']) . (strtolower($dir) === 'desc' ? ' DESC' : ' ASC');
        $pageSize = max(1, min(200, $pageSize));
        $page = max(1, $page);

        $total = (int) $this->db->value("SELECT COUNT(*) FROM \"Jobs\" j WHERE {$where}", $params);
        $rows = $this->db->select(
            "SELECT j.\"JobId\", j.\"Title\", j.\"EmployerName\", j.\"ExpireDate\", j.\"LastUpdated\", j.\"DatePosted\", j.\"JobSourceId\",
                    j.\"OriginalSource\", j.\"ExternalSourceUrl\", l.\"Label\" AS \"Location\"
               FROM \"Jobs\" j
               LEFT JOIN \"Locations\" l ON l.\"LocationId\" = j.\"LocationId\"
              WHERE {$where}
              ORDER BY {$orderBy}, j.\"JobId\"
              LIMIT :limit OFFSET :offset",
            $params + ['limit' => $pageSize, 'offset' => ($page - 1) * $pageSize],
        );

        return ['total' => $total, 'data' => array_map($this->present(...), $rows)];
    }

    /**
     * Turns what the admin typed into the LIKE term for JobId. Pasted job-board URLs are reduced to their
     * job id; otherwise a long number anywhere in the text is treated as the id.
     */
    public static function searchTerm(string $searchBy): string
    {
        if (self::isUrl($searchBy)) {
            if (preg_match('~job-details/([a-z0-9]+)~', $searchBy, $m)) {
                return self::escapeLike($m[1]);
            }
            if (preg_match_all('/\d+/', $searchBy, $m)) {
                $numbers = $m[0];
                // Longest run of digits wins; ties go to the larger number.
                usort($numbers, static fn (string $a, string $b): int => [strlen($b), $b] <=> [strlen($a), $a]);
                if (strlen($numbers[0]) > 6) {
                    return $numbers[0];
                }
            }
        }

        return self::escapeLike($searchBy) . '%';
    }

    /** Whether the search text is a pasted job board / Job Bank address rather than an id or words. */
    public static function isUrl(string $searchBy): bool
    {
        foreach (['workbc.ca', 'jobbank.gc.ca', 'localhost', 'idir.'] as $marker) {
            if (str_contains($searchBy, $marker)) {
                return true;
            }
        }

        return false;
    }

    /** Removes a job from the job board: SQL first, then Elasticsearch; the SQL rolls back if the index delete fails. */
    public function delete(string $jobId, int $currentAdminId): void
    {
        $job = $this->db->first('SELECT "JobId", "IsActive", "JobSourceId" FROM "Jobs" WHERE "JobId" = :id', ['id' => $jobId]);
        if ($job === null) {
            throw HttpException::notFound('Job not found');
        }
        if ((int) $job['JobSourceId'] === self::SOURCE_FEDERAL) {
            throw new HttpException(422, 'National Job Bank postings cannot be deleted here.');
        }

        $this->db->transaction(function () use ($jobId, $currentAdminId): void {
            $now = Database::now();
            $this->db->execute('UPDATE "Jobs" SET "IsActive" = false WHERE "JobId" = :id', ['id' => $jobId]);
            $this->db->execute(
                'INSERT INTO "DeletedJobs" ("JobId", "DeletedByAdminUserId", "DateDeleted")
                 SELECT :id, :admin, :now WHERE NOT EXISTS (SELECT 1 FROM "DeletedJobs" WHERE "JobId" = :id)',
                ['id' => $jobId, 'admin' => $currentAdminId, 'now' => $now],
            );

            $current = $this->db->first(
                'SELECT * FROM "JobVersions" WHERE "JobId" = :id AND "IsCurrentVersion" = true ORDER BY "VersionNumber" DESC LIMIT 1',
                ['id' => $jobId],
            );
            if ($current !== null) {
                $this->db->execute(
                    'UPDATE "JobVersions" SET "IsCurrentVersion" = false, "DateVersionEnd" = :now WHERE "Id" = :vid',
                    ['now' => $now, 'vid' => (int) $current['Id']],
                );
                $this->db->execute(
                    'INSERT INTO "JobVersions" ("JobId", "DateVersionStart", "DatePosted", "ActualDatePosted", "DateFirstImported",
                                                "JobSourceId", "IndustryId", "NocCodeId", "NocCodeId2021", "IsActive",
                                                "PositionsAvailable", "LocationId", "IsCurrentVersion", "VersionNumber")
                     SELECT "JobId", :now, "DatePosted", "ActualDatePosted", "DateFirstImported",
                            "JobSourceId", "IndustryId", "NocCodeId", "NocCodeId2021", false,
                            "PositionsAvailable", "LocationId", true, "VersionNumber" + 1
                       FROM "JobVersions" WHERE "Id" = :vid',
                    ['now' => $now, 'vid' => (int) $current['Id']],
                );
            }

            $this->db->execute(
                'UPDATE "SavedJobs" SET "DateDeleted" = :now, "IsDeleted" = true, "Note" = \'Job deleted\', "NoteUpdatedDate" = :now
                  WHERE "JobId" = :id',
                ['now' => $now, 'id' => $jobId],
            );

            // External jobs: mark as expired and drop the staging row so the indexer does not put it back.
            $staged = $this->db->value('SELECT 1 FROM "ImportedJobsWanted" WHERE "JobId" = :id', ['id' => $jobId]);
            if ($staged !== null) {
                $updated = $this->db->execute(
                    'UPDATE "ExpiredJobs" SET "DateRemoved" = :now, "RemovedFromElasticsearch" = true WHERE "JobId" = :id',
                    ['now' => $now, 'id' => $jobId],
                );
                if ($updated === 0) {
                    $this->db->execute(
                        'INSERT INTO "ExpiredJobs" ("JobId", "DateRemoved", "RemovedFromElasticsearch") VALUES (:id, :now, true)',
                        ['id' => $jobId, 'now' => $now],
                    );
                }
                $this->db->execute('DELETE FROM "ImportedJobsWanted" WHERE "JobId" = :id', ['id' => $jobId]);
            }

            $this->elastic->deleteJob($jobId);
        });
    }

    /** @return array<string,mixed> */
    public function history(string $jobId): array
    {
        $jobIdRow = $this->db->first(
            'SELECT "DateFirstImported", "JobSourceId" FROM "JobIds" WHERE CAST("Id" AS varchar) = :id',
            ['id' => $jobId],
        );
        if ($jobIdRow === null) {
            throw HttpException::notFound('Job not found');
        }
        $job = $this->db->first('SELECT "Title", "City" FROM "Jobs" WHERE "JobId" = :id', ['id' => $jobId]);
        $importer = (int) $jobIdRow['JobSourceId'] === self::SOURCE_EXTERNAL ? 'WorkBC.Importers.Innovibe' : 'WorkBC.Importers.Federal';

        $items = [[
            'activity' => 'Job created',
            'date' => $jobIdRow['DateFirstImported'],
            'editor' => $importer,
            'from' => '-',
            'to' => '-',
        ]];

        $versions = $this->db->select(
            'SELECT v.*, l."City" AS "LocationCity" FROM "JobVersions" v
               LEFT JOIN "Locations" l ON l."LocationId" = v."LocationId"
              WHERE v."JobId" = :id ORDER BY v."VersionNumber"',
            ['id' => $jobId],
        );
        for ($i = 1, $n = count($versions); $i < $n; $i++) {
            $old = $versions[$i - 1];
            $new = $versions[$i];
            $add = static function (string $activity, string $from, string $to) use (&$items, $new, $importer): void {
                $items[] = ['activity' => $activity, 'date' => $new['DateVersionStart'], 'editor' => $importer, 'from' => $from, 'to' => $to];
            };
            if ((bool) $old['IsActive'] !== (bool) $new['IsActive']) {
                $add('Job status updated', $old['IsActive'] ? 'Active' : 'Inactive', $new['IsActive'] ? 'Active' : 'Inactive');
            }
            if ($old['DatePosted'] !== $new['DatePosted']) {
                $add('Date refreshed updated', self::minute($old['DatePosted']), self::minute($new['DatePosted']));
            }
            if ($old['IndustryId'] !== $new['IndustryId']) {
                $add('Industry id updated', (string) ($old['IndustryId'] ?? ''), (string) ($new['IndustryId'] ?? ''));
            }
            if ($old['NocCodeId2021'] !== $new['NocCodeId2021']) {
                $add('NOC code updated', sprintf('%05d', (int) $old['NocCodeId2021']), sprintf('%05d', (int) $new['NocCodeId2021']));
            }
            if ($old['LocationId'] !== $new['LocationId']) {
                $add('City updated', (string) ($old['LocationCity'] ?? ''), (string) ($new['LocationCity'] ?? ''));
            }
            if ($old['PositionsAvailable'] !== $new['PositionsAvailable']) {
                $add('Positions available updated', (string) $old['PositionsAvailable'], (string) $new['PositionsAvailable']);
            }
        }

        $deleted = $this->db->first(
            'SELECT d."DateDeleted", a."DisplayName" FROM "DeletedJobs" d
               LEFT JOIN "AdminUsers" a ON a."Id" = d."DeletedByAdminUserId" WHERE d."JobId" = :id',
            ['id' => $jobId],
        );
        if ($deleted !== null) {
            $items[] = [
                'activity' => 'Job was deleted',
                'date' => $deleted['DateDeleted'],
                'editor' => DisplayName::clean((string) ($deleted['DisplayName'] ?? 'unknown admin user')),
                'from' => '-',
                'to' => '-',
            ];
        }

        return [
            'jobId' => $jobId,
            'title' => (string) ($job['Title'] ?? ''),
            'city' => (string) ($job['City'] ?? ''),
            'items' => $items,
        ];
    }

    public static function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    private static function minute(mixed $timestamp): string
    {
        return $timestamp === null ? '' : date('Y-m-d H:i', strtotime((string) $timestamp)) . ' PT';
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function present(array $row): array
    {
        $federal = (int) $row['JobSourceId'] === self::SOURCE_FEDERAL;

        return [
            'jobId' => (string) $row['JobId'],
            'title' => (string) ($row['Title'] ?? ''),
            'employer' => (string) ($row['EmployerName'] ?? ''),
            'location' => (string) ($row['Location'] ?? ''),
            'datePosted' => $row['DatePosted'],
            'expireDate' => $row['ExpireDate'],
            'lastUpdated' => $row['LastUpdated'],
            'jobSourceId' => (int) $row['JobSourceId'],
            'jobSource' => $federal ? 'Federal Job Bank' : 'External Job Posting API',
            'originalSource' => (string) ($row['OriginalSource'] ?? ''),
            'url' => $federal
                ? rtrim($this->config->jbSearchUrl, '/') . '/#/job-details/' . rawurlencode((string) $row['JobId'])
                : (string) ($row['ExternalSourceUrl'] ?? ''),
        ];
    }
}
