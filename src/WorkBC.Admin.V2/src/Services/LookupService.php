<?php

declare(strict_types=1);

namespace WorkBC\AdminV2\Services;

use WorkBC\AdminV2\Auth\Roles;
use Predis\Client as RedisClient;
use WorkBC\AdminV2\Db\Database;

/** Dropdown data – port of WorkBC.Admin's SelectListService and the UserManagement lookup actions. */
final class LookupService
{
    public const CANADA_COUNTRY_ID = 37;
    public const BC_PROVINCE_ID = 2;

    private const JOB_YEARS_CACHE_KEY = 'jbadmin2:lookups:job-years';
    private const JOB_YEARS_CACHE_SECONDS = 86400;

    public function __construct(private readonly Database $db, private readonly ?RedisClient $redis = null)
    {
    }

    /** @return array<string,mixed> */
    public function all(): array
    {
        return [
            'countries' => $this->db->select('SELECT "Id" AS id, "Name" AS name FROM "Countries" ORDER BY "SortOrder", "Name"'),
            'regions' => $this->regions(false),
            'regionsIncludingHidden' => $this->regions(true),
            'securityQuestions' => $this->db->select('SELECT "Id" AS id, "QuestionText" AS name FROM "SecurityQuestions" ORDER BY "Id"'),
            'adminLevels' => array_map(
                static fn (int $level): array => ['id' => $level, 'name' => Roles::LABELS[$level]],
                array_keys(Roles::LABELS),
            ),
            'nocCategories' => [
                'broad' => $this->nocCategories(1),
                'major' => $this->nocCategories(2),
                'subMajor' => $this->nocCategories(3),
                'minor' => $this->nocCategories(4),
                'unit' => $this->db->select(
                    'SELECT "Code" AS id, "Code" || \' – \' || "Title" AS name FROM "NocCodes2021" ORDER BY "Code"',
                ),
            ],
            'jobYears' => $this->jobYears(),
            'jobSeekerYears' => $this->jobSeekerYears(),
        ];
    }

    /** @return list<array<string,mixed>> */
    public function regions(bool $includeHidden): array
    {
        $where = $includeHidden ? '' : 'WHERE "IsHidden" = false';

        return $this->db->select("SELECT \"Id\" AS id, \"Name\" AS name FROM \"Regions\" {$where} ORDER BY \"ListOrder\"");
    }

    /** B.C. first, then alphabetical. Only Canada has provinces. @return list<array<string,mixed>> */
    public function provinces(int $countryId): array
    {
        if ($countryId !== self::CANADA_COUNTRY_ID) {
            return [];
        }

        return $this->db->select(
            'SELECT "ProvinceId" AS id, "Name" AS name FROM "Provinces"
              ORDER BY CASE WHEN "ProvinceId" = ' . self::BC_PROVINCE_ID . ' THEN 0 ELSE 1 END, "Name"',
        );
    }

    /** @return list<array<string,mixed>> */
    public function cities(): array
    {
        return $this->db->select(
            'SELECT DISTINCT "LocationId" AS id, TRIM("City") AS city, "IsDuplicate" AS "isDuplicate"
               FROM "Locations" WHERE "IsHidden" = false AND "LocationId" > 0 ORDER BY city',
        );
    }

    /** Regions that contain a city with the same name as the given location. @return list<array<string,mixed>> */
    public function regionsForLocation(int $locationId): array
    {
        return $this->db->select(
            'SELECT DISTINCT r."Id" AS id, r."Name" AS name
               FROM "Regions" r
               JOIN "Locations" c ON c."RegionId" = r."Id"
              WHERE c."City" = (SELECT "City" FROM "Locations" WHERE "LocationId" = :id LIMIT 1)
              ORDER BY r."Name"',
            ['id' => $locationId],
        );
    }

    public function regionName(?int $regionId): ?string
    {
        if ($regionId === null) {
            return null;
        }
        $name = $this->db->value('SELECT "Name" FROM "Regions" WHERE "Id" = :id', ['id' => $regionId]);

        return $name === null ? null : (string) $name;
    }

    /** @return list<array<string,mixed>> */
    private function nocCategories(int $level): array
    {
        return $this->db->select(
            'SELECT "CategoryCode" AS id, "CategoryCode" || \' – \' || "Title" AS name
               FROM "NocCategories2021" WHERE "Level" = :level ORDER BY "CategoryCode"',
            ['level' => $level],
        );
    }

    /** Fiscal-year end years that have job data. @return list<int> */
    private function jobYears(): array
    {
        $years = $this->importYears();
        // The current year is always offered, so a new year shows up on January 1 without waiting for the cached list.
        $years[] = (int) date('Y');
        $years = array_values(array_unique($years));
        sort($years);
        if ((int) date('n') >= 4) {
            $years[] = max($years) + 1;
        }

        return $years;
    }

    /**
     * Years that have imported jobs. Finding them reads the whole "Jobs" table (about 5 seconds), and every
     * page asks for the lookups, so the list is kept for a day; past years never change.
     *
     * @return list<int>
     */
    private function importYears(): array
    {
        try {
            $json = $this->redis !== null ? $this->redis->get(self::JOB_YEARS_CACHE_KEY) : @file_get_contents($this->jobYearsFile());
            $cached = is_string($json) ? json_decode($json, true) : null;
            if (is_array($cached) && ($cached['expires'] ?? 0) > time() && is_array($cached['years'] ?? null) && $cached['years'] !== []) {
                return array_map('intval', $cached['years']);
            }
        } catch (\Throwable) {
            // Cache unavailable: fall through to the query.
        }

        $years = array_map(
            static fn (array $row): int => (int) $row['y'],
            $this->db->select('SELECT DISTINCT CAST(EXTRACT(YEAR FROM "DateFirstImported") AS INT) AS y FROM "Jobs" ORDER BY y'),
        );
        if ($years !== []) {
            try {
                $json = json_encode(['expires' => time() + self::JOB_YEARS_CACHE_SECONDS, 'years' => $years], JSON_THROW_ON_ERROR);
                if ($this->redis !== null) {
                    $this->redis->setex(self::JOB_YEARS_CACHE_KEY, self::JOB_YEARS_CACHE_SECONDS, $json);
                } else {
                    file_put_contents($this->jobYearsFile(), $json, LOCK_EX);
                }
            } catch (\Throwable) {
            }
        }

        return $years;
    }

    private function jobYearsFile(): string
    {
        return sys_get_temp_dir() . '/' . str_replace(':', '-', self::JOB_YEARS_CACHE_KEY) . '.json';
    }

    /** @return list<int> */
    private function jobSeekerYears(): array
    {
        $last = (int) date('Y') + ((int) date('n') >= 4 ? 1 : 0);

        return range(2013, $last);
    }
}
