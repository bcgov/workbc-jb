<?php

declare(strict_types=1);

namespace WorkBC\AdminV2\Services;

use Predis\Client as RedisClient;
use Psr\Log\LoggerInterface;
use WorkBC\AdminV2\Db\Database;

/**
 * Numbers behind the landing-page charts. New in V2 (the .NET admin had no dashboard).
 * Each section is queried on its own so one slow or failing query never blanks the whole page.
 */
final class DashboardService
{
    private const CACHE_SECONDS = 600;

    private bool $sectionFailed = false;

    public function __construct(private readonly Database $db, private readonly LoggerInterface $logger, private readonly ?RedisClient $redis = null)
    {
    }

    /** @return array<string,mixed> */
    /**
     * The figures take several seconds to compute (the Jobs table holds every posting ever imported),
     * so they are kept for ten minutes. $refresh forces a recount.
     */
    public function summary(bool $includeActivity, bool $refresh = false): array
    {
        $key = 'jbadmin2:dashboard:' . ($includeActivity ? 'full' : 'basic');
        if (!$refresh) {
            $cached = $this->cacheGet($key);
            if ($cached !== null) {
                return $cached;
            }
        }
        $this->sectionFailed = false;
        $data = $this->build($includeActivity);
        if (!$this->sectionFailed) {
            $this->cachePut($key, $data);
        }

        return $data;
    }

    private function build(bool $includeActivity): array
    {
        $importedFrom = date('Y-m-d', strtotime('-29 days'));
        // One pass over Jobs for all five job charts: only a small share of its rows is active or recent,
        // and there is no index on either condition, so each chart would otherwise scan the whole table.
        $this->section('jobs', function () use ($importedFrom): array {
            $this->db->execute('DROP TABLE IF EXISTS pg_temp.dashboard_jobs');
            $this->db->execute(
                'CREATE TEMP TABLE dashboard_jobs AS
                 SELECT "JobSourceId", "PositionsAvailable", "LocationId", "City", "IndustryId", "DateFirstImported",
                        ("IsActive" = true AND "ExpireDate" > :now) AS "Active"
                   FROM "Jobs"
                  WHERE ("IsActive" = true AND "ExpireDate" > :now) OR "DateFirstImported" >= :from',
                ['now' => Database::now(), 'from' => $importedFrom],
            );

            return [];
        }, 60);
        $activeJob = 'j."Active"';

        $data = [
            'generatedAt' => date('Y-m-d g:i A') . ' PT',
            'jobSeekersByStatus' => $this->section('jobSeekersByStatus', fn (): array => array_map(
                static fn (array $r): array => [
                    'status' => JobSeekerService::STATUS_NAMES[(int) $r['AccountStatus']] ?? (string) $r['AccountStatus'],
                    'count' => (int) $r['Count'],
                ],
                $this->db->select('SELECT "AccountStatus", Count(*) AS "Count" FROM "AspNetUsers" GROUP BY "AccountStatus" ORDER BY "AccountStatus"'),
            )),
            'registrationsByMonth' => $this->section('registrationsByMonth', fn (): array => self::fillMonths(
                $this->db->select(
                    'SELECT to_char("DateRegistered", \'YYYY-MM\') AS "Key", Count(*) AS "Count" FROM "AspNetUsers"
                      WHERE "DateRegistered" >= :from GROUP BY 1',
                    ['from' => date('Y-m-01', strtotime('first day of -11 months'))],
                ),
            )),
            'registrationsByDay' => $this->section('registrationsByDay', fn (): array => self::fillDays(
                $this->db->select(
                    'SELECT to_char("DateRegistered", \'YYYY-MM-DD\') AS "Key", Count(*) AS "Count" FROM "AspNetUsers"
                      WHERE "DateRegistered" >= :from GROUP BY 1',
                    ['from' => date('Y-m-d', strtotime('-29 days'))],
                ),
                ['Count' => 'count'],
            )),
            'jobsBySource' => $this->section('jobsBySource', fn (): array => array_map(
                static fn (array $r): array => ['source' => (string) $r['Source'], 'postings' => (int) $r['Postings'], 'vacancies' => (int) $r['Vacancies']],
                $this->db->select(
                    "SELECT s.\"GroupName\" AS \"Source\", Count(*) AS \"Postings\", Coalesce(Sum(j.\"PositionsAvailable\"), 0) AS \"Vacancies\"
                       FROM dashboard_jobs j INNER JOIN \"JobSources\" s ON s.\"Id\" = j.\"JobSourceId\"
                      WHERE {$activeJob} GROUP BY s.\"GroupName\" ORDER BY 2 DESC",
                ),
            )),
            'jobsImportedByDay' => $this->section('jobsImportedByDay', fn (): array => self::fillDays(
                $this->db->select(
                    'SELECT to_char("DateFirstImported", \'YYYY-MM-DD\') AS "Key",
                            Count(*) FILTER (WHERE "JobSourceId" = 1) AS "Federal",
                            Count(*) FILTER (WHERE "JobSourceId" <> 1) AS "External"
                       FROM dashboard_jobs WHERE "DateFirstImported" >= :from GROUP BY 1',
                    ['from' => $importedFrom],
                ),
                ['Federal' => 'federal', 'External' => 'external'],
            )),
            'jobsByRegion' => $this->section('jobsByRegion', fn (): array => array_map(
                static fn (array $r): array => ['region' => (string) $r['Region'], 'postings' => (int) $r['Postings'], 'vacancies' => (int) $r['Vacancies']],
                $this->db->select(
                    "SELECT Coalesce(r.\"Name\", 'N/A') AS \"Region\", Count(*) AS \"Postings\", Coalesce(Sum(j.\"PositionsAvailable\"), 0) AS \"Vacancies\"
                       FROM dashboard_jobs j
                       LEFT JOIN \"Locations\" l ON l.\"LocationId\" = j.\"LocationId\"
                       LEFT JOIN \"Regions\" r ON r.\"Id\" = l.\"RegionId\"
                      WHERE {$activeJob} GROUP BY 1 ORDER BY 2 DESC",
                ),
            )),
            'topCities' => $this->section('topCities', fn (): array => array_map(
                static fn (array $r): array => ['city' => (string) $r['City'], 'postings' => (int) $r['Postings'], 'vacancies' => (int) $r['Vacancies']],
                $this->db->select(
                    "SELECT j.\"City\", Count(*) AS \"Postings\", Coalesce(Sum(j.\"PositionsAvailable\"), 0) AS \"Vacancies\"
                       FROM dashboard_jobs j
                      WHERE {$activeJob} AND Coalesce(j.\"City\", '') NOT IN ('', 'Multiple Locations', 'Unavailable', 'Virtual Jobs')
                      GROUP BY j.\"City\" ORDER BY 2 DESC LIMIT 10",
                ),
            )),
            'topIndustries' => $this->section('topIndustries', fn (): array => array_map(
                static fn (array $r): array => ['industry' => (string) $r['Industry'], 'postings' => (int) $r['Postings'], 'vacancies' => (int) $r['Vacancies']],
                $this->db->select(
                    "SELECT i.\"Title\" AS \"Industry\", Count(*) AS \"Postings\", Coalesce(Sum(j.\"PositionsAvailable\"), 0) AS \"Vacancies\"
                       FROM dashboard_jobs j INNER JOIN \"Industries\" i ON i.\"Id\" = j.\"IndustryId\"
                      WHERE {$activeJob} GROUP BY i.\"Title\" ORDER BY 2 DESC LIMIT 10",
                ),
            )),
            'employmentGroups' => $this->section('employmentGroups', function (): array {
                $sums = [];
                foreach (array_keys(JobSeekerService::FLAGS) as $column) {
                    $sums[] = "Count(*) FILTER (WHERE f.\"{$column}\") AS \"{$column}\"";
                }
                $row = $this->db->first(
                    'SELECT ' . implode(', ', $sums) . ' FROM "JobSeekerFlags" f
                      INNER JOIN "AspNetUsers" u ON u."Id" = f."AspNetUserId" WHERE u."AccountStatus" = :active',
                    ['active' => JobSeekerService::STATUS_ACTIVE],
                ) ?? [];
                $groups = [];
                foreach (JobSeekerService::FLAGS as $column => $label) {
                    $groups[] = ['group' => str_replace(' of the Canadian Armed Forces', '', preg_replace('/ edited$/', '', $label) ?? $label), 'count' => (int) ($row[$column] ?? 0)];
                }

                return $groups;
            }),
            'recentActivity' => [],
        ];

        if ($includeActivity) {
            $data['recentActivity'] = $this->section('recentActivity', fn (): array => array_map(
                static fn (array $r): array => [
                    'jobSeekerId' => (string) $r['AspNetUserId'],
                    'jobSeeker' => trim(($r['FirstName'] ?? '') . ' ' . ($r['LastName'] ?? '')),
                    'field' => (string) $r['Field'],
                    'date' => (string) $r['DateUpdated'],
                    'editor' => $r['Editor'] === null ? 'Job seeker' : (string) $r['Editor'],
                ],
                $this->db->select(
                    'SELECT l."AspNetUserId", l."Field", l."DateUpdated", u."FirstName", u."LastName", a."DisplayName" AS "Editor"
                       FROM "JobSeekerChangeLog" l
                       INNER JOIN "AspNetUsers" u ON u."Id" = l."AspNetUserId"
                       LEFT JOIN "AdminUsers" a ON a."Id" = l."ModifiedByAdminUserId"
                      ORDER BY l."Id" DESC LIMIT 12',
                ),
            ));
        }

        return $data;
    }

    /**
     * @param callable():array<int|string,mixed> $query
     * @return array<int|string,mixed>
     */
    private function section(string $name, callable $query, int $timeoutSeconds = 20): array
    {
        try {
            $this->db->pdo()->exec('SET statement_timeout = ' . ($timeoutSeconds * 1000));

            return $query();
        } catch (\Throwable $e) {
            $this->sectionFailed = true;
            $this->logger->error("Dashboard section {$name} failed: " . $e->getMessage());

            return [];
        } finally {
            try {
                $this->db->pdo()->exec('SET statement_timeout = 0');
            } catch (\Throwable) {
            }
        }
    }

    /** @return array<string,mixed>|null */
    private function cacheGet(string $key): ?array
    {
        try {
            $json = $this->redis !== null ? $this->redis->get($key) : @file_get_contents($this->cacheFile($key));
            if (!is_string($json) || $json === '') {
                return null;
            }
            $entry = json_decode($json, true);

            return is_array($entry) && ($entry['expires'] ?? 0) > time() && is_array($entry['data'] ?? null) ? $entry['data'] : null;
        } catch (\Throwable $e) {
            $this->logger->warning('Dashboard cache read failed: ' . $e->getMessage());

            return null;
        }
    }

    /** @param array<string,mixed> $data */
    private function cachePut(string $key, array $data): void
    {
        try {
            $json = json_encode(['expires' => time() + self::CACHE_SECONDS, 'data' => $data], JSON_THROW_ON_ERROR);
            if ($this->redis !== null) {
                $this->redis->setex($key, self::CACHE_SECONDS, $json);
            } else {
                file_put_contents($this->cacheFile($key), $json, LOCK_EX);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Dashboard cache write failed: ' . $e->getMessage());
        }
    }

    private function cacheFile(string $key): string
    {
        return sys_get_temp_dir() . '/' . str_replace(':', '-', $key) . '.json';
    }

    /**
     * @param list<array<string,mixed>> $rows Key = YYYY-MM
     * @return list<array{month:string, label:string, count:int}>
     */
    public static function fillMonths(array $rows, ?int $nowTimestamp = null): array
    {
        $byKey = array_column($rows, 'Count', 'Key');
        $first = strtotime(date('Y-m-01', $nowTimestamp ?? time()));
        $out = [];
        for ($i = 11; $i >= 0; $i--) {
            $month = strtotime("-{$i} months", $first);
            $key = date('Y-m', $month);
            $out[] = ['month' => $key, 'label' => date('M Y', $month), 'count' => (int) ($byKey[$key] ?? 0)];
        }

        return $out;
    }

    /**
     * @param list<array<string,mixed>> $rows Key = YYYY-MM-DD
     * @param array<string,string> $columns SQL column => output key
     * @return list<array<string,int|string>>
     */
    public static function fillDays(array $rows, array $columns, ?int $nowTimestamp = null): array
    {
        $byKey = array_column($rows, null, 'Key');
        $today = strtotime(date('Y-m-d', $nowTimestamp ?? time()));
        $out = [];
        for ($i = 29; $i >= 0; $i--) {
            $day = strtotime("-{$i} days", $today);
            $key = date('Y-m-d', $day);
            $point = ['date' => $key, 'label' => date('M j', $day)];
            foreach ($columns as $column => $name) {
                $point[$name] = (int) ($byKey[$key][$column] ?? 0);
            }
            $out[] = $point;
        }

        return $out;
    }
}
