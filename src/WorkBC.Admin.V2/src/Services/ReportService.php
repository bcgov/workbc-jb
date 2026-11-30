<?php

declare(strict_types=1);

namespace WorkBC\AdminV2\Services;

use DateTimeImmutable;
use WorkBC\AdminV2\Db\Database;
use WorkBC\AdminV2\Http\HttpException;
use WorkBC\AdminV2\Support\Matrix;
use WorkBC\AdminV2\Support\SqlFile;
use WorkBC\AdminV2\Support\XlsxWriter;

/**
 * The ten reports of the old admin's Reports area. Every report returns the same shape
 * (header lines, tables, charts) so the SPA renders them with one component. The SQL lives in
 * resources/sql and is the same text the .NET Dapper query services ran.
 */
final class ReportService
{
    public const REPORTS = [
        'job-seeker-account' => 'Job Seeker Account Report',
        'job-seeker-detail' => 'Job Seeker Detail Report',
        'job-seekers-by-city' => 'Job Seekers by City',
        'job-seekers-by-location' => 'Job Seekers by Location',
        'jobs-by-city' => 'Jobs by City',
        'jobs-by-industry' => 'Jobs by Industry',
        'jobs-by-region' => 'Jobs by Region',
        'jobs-by-source' => 'Jobs by Source',
        'noc-code-summary' => 'NOC Code Summary',
        'top-20-noc-codes' => 'Top 20 NOC Codes',
    ];

    private const QUERY_TIMEOUT_SECONDS = 120;
    private const DETAIL_SCREEN_ROWS = 2000;
    private const DETAIL_EXCEL_ROWS = 1000000;
    private const NON_CITIES = ['Multiple Locations', 'Unavailable', 'Virtual Jobs'];

    /** JobSeekerStats label key => [section, order within section]. Keys not listed are not displayed. */
    private const ACCOUNT_LABELS = [
        'REGD' => ['STATUS', 1], 'NOAC' => ['STATUS', 2], 'DEAC' => ['STATUS', 3], 'DEL' => ['STATUS', 4],
        'APPR' => ['GROUPS', 1], 'INDP' => ['GROUPS', 2], 'MAT' => ['GROUPS', 3], 'IMMG' => ['GROUPS', 4], 'PWD' => ['GROUPS', 5],
        'STUD' => ['GROUPS', 6], 'VET' => ['GROUPS', 7], 'VMIN' => ['GROUPS', 8], 'YTH' => ['GROUPS', 9],
        'LOGN' => ['ACTIVITY', 1], 'ALRT' => ['ACTIVITY', 2], 'CAPR' => ['ACTIVITY', 3], 'INPR' => ['ACTIVITY', 4],
    ];

    private const ACCOUNT_SECTIONS = [
        'STATUS' => ['ACCOUNTS BY STATUS', ' - Account Status'],
        'GROUPS' => ['JOB SEEKER EMPLOYMENT GROUPS', ' - Job Seeker Employment Groups'],
        'ACTIVITY' => ['ACCOUNT ACTIVITY', ' - Account Activity'],
    ];

    private const NOC_LEVELS = [
        'broad' => 'Broad category',
        'major' => 'Major group',
        'subMajor' => 'Sub Major group',
        'minor' => 'Minor group',
        'unit' => 'Unit group',
    ];

    public function __construct(private readonly Database $db, private readonly LookupService $lookups)
    {
    }

    /**
     * @param array<string,mixed> $q query-string parameters
     * @return array<string,mixed>
     */
    public function run(string $slug, array $q): array
    {
        return match ($slug) {
            'job-seeker-account' => $this->jobSeekerAccount($q),
            'job-seeker-detail' => $this->jobSeekerDetail($q),
            'job-seekers-by-city' => $this->jobSeekersByCity($q),
            'job-seekers-by-location' => $this->jobSeekersByLocation($q),
            'jobs-by-city' => $this->jobsByCity($q),
            'jobs-by-industry' => $this->jobsByIndustry($q),
            'jobs-by-region' => $this->jobsByRegionOrSource($q, true),
            'jobs-by-source' => $this->jobsByRegionOrSource($q, false),
            'noc-code-summary' => $this->nocCodeSummary($q),
            'top-20-noc-codes' => $this->top20NocCodes($q),
            default => throw HttpException::notFound('Unknown report'),
        };
    }

    // ======================================================== matrix reports

    /** @param array<string,mixed> $q */
    private function jobSeekerAccount(array $q): array
    {
        $range = $this->matrixRange($q);
        $reportType = strtoupper(self::str($q, 'reportType', 'ALL'));
        if ($reportType !== 'ALL' && !isset(self::ACCOUNT_SECTIONS[$reportType])) {
            $reportType = 'ALL';
        }
        $regionId = self::str($q, 'regionId') === '' ? null : (int) $q['regionId'];
        $control = $this->totalToDateControl();
        $currentPeriodId = $control === null ? 2147483647 : (int) $control['WeeklyPeriodId'];

        $rows = match ($range['type']) {
            Matrix::YEARLY => $this->db->select(SqlFile::load('JobSeekerAccount.RunYearly'), [
                'StartYear' => $range['fiscalYearFrom'], 'EndYear' => $range['fiscalYearTo'],
                'CurrentPeriodId' => $currentPeriodId, 'RegionId' => $regionId,
            ]),
            Matrix::MONTHLY => $this->db->select(SqlFile::load('JobSeekerAccount.RunMonthly'), [
                'StartDate' => $range['start']->format('Y-m-d'), 'EndDate' => $range['end']->format('Y-m-d'),
                'CurrentPeriodId' => $currentPeriodId, 'RegionId' => $regionId,
            ]),
            default => $this->db->select(SqlFile::load('JobSeekerAccount.RunWeekly'), [
                'Year' => $range['year'], 'Month' => $range['month'], 'RegionId' => $regionId,
            ]),
        };

        $pivot = Matrix::pivot($rows, $range['type'], 'Value');
        $totalHeading = Matrix::totalHeading($range['type'], $range['start'], $range['end'], new DateTimeImmutable());
        $tables = [];
        $charts = [];
        foreach (self::ACCOUNT_SECTIONS as $section => [$sectionTitle]) {
            if ($reportType !== 'ALL' && $reportType !== $section) {
                continue;
            }
            $body = [];
            foreach ($pivot['rows'] as $row) {
                [$rowSection, $order] = self::ACCOUNT_LABELS[(string) $row['first']['LabelKey']] ?? ['NONE', 0];
                if ($rowSection === $section) {
                    $body[] = $row + ['sortOrder' => $order];
                }
            }
            usort($body, static fn (array $a, array $b): int => $a['sortOrder'] <=> $b['sortOrder']);
            $tables[] = $this->matrixTable($sectionTitle, $pivot['headings'], $totalHeading, $body, null);
            $charts[] = $this->matrixChart(ucwords(strtolower($sectionTitle)), $pivot['headings'], $body, $section === 'STATUS' ? 'line' : 'bar');
        }

        $timestamp = $control === null ? null : new DateTimeImmutable((string) $control['DateCalculated']);

        return $this->result(
            self::REPORTS['job-seeker-account'] . ($reportType === 'ALL' ? '' : self::ACCOUNT_SECTIONS[$reportType][1]),
            [$this->periodLine($range), $this->regionLine($regionId)],
            $tables,
            $charts,
            ['Data for this report is refreshed every 12 hours.' . self::nextRefresh($timestamp)],
            $timestamp,
        );
    }

    /** @param array<string,mixed> $q */
    private function jobSeekersByLocation(array $q): array
    {
        $range = $this->matrixRange($q);
        $rows = match ($range['type']) {
            Matrix::YEARLY => $this->db->select(SqlFile::load('JobSeekersByLocation.RunYearly'), ['StartYear' => $range['fiscalYearFrom'], 'EndYear' => $range['fiscalYearTo']]),
            Matrix::MONTHLY => $this->db->select(SqlFile::load('JobSeekersByLocation.RunMonthly'), ['StartDate' => $range['start']->format('Y-m-d'), 'EndDate' => $range['end']->format('Y-m-d')]),
            default => $this->db->select(SqlFile::load('JobSeekersByLocation.RunWeekly'), ['Year' => $range['year'], 'Month' => $range['month']]),
        };

        $pivot = Matrix::pivot($rows, $range['type'], 'Users');
        // B.C. regions by size, then the two "outside" buckets last.
        $rank = static fn (string $label): int => match (true) {
            $label === 'Outside BC' => 1,
            $label === 'Outside Canada' => 2,
            str_starts_with($label, 'Outside') => 3,
            default => 0,
        };
        $body = Matrix::sort(array_map(static fn (array $row): array => $row + ['sortOrder' => $rank($row['label'])], $pivot['rows']));

        $now = new DateTimeImmutable();
        $control = $this->totalToDateControl();
        $timestamp = $control === null ? null : new DateTimeImmutable((string) $control['DateCalculated']);
        $periodToDate = $range['end'] > $now;
        $countAsOf = $periodToDate ? ($timestamp ?? $now) : $range['end'];
        $totalJobSeekers = (int) $this->db->value(
            SqlFile::load('JobSeekersByLocation.GetTotalJobSeekerCount'),
            ['EndDate' => $countAsOf->modify('+1 day')->format('Y-m-d H:i:s')],
        );

        $totalHeading = Matrix::totalHeading($range['type'], $range['start'], $range['end'], $now);

        return $this->result(
            self::REPORTS['job-seekers-by-location'],
            [
                $this->periodLine($range),
                [
                    'label' => $periodToDate ? 'Total registered users as of report date' : 'Total registered users at end of reporting period',
                    'value' => number_format($totalJobSeekers),
                ],
            ],
            [$this->matrixTable(null, $pivot['headings'], $totalHeading, $body, 'TOTAL ALL LOCATIONS')],
            [$this->matrixChart('New registrations by location', $pivot['headings'], $body, 'stacked')],
            ['Data for this report is refreshed every 12 hours.' . self::nextRefresh($timestamp)],
            $timestamp,
        );
    }

    /** @param array<string,mixed> $q */
    private function jobsByRegionOrSource(array $q, bool $byRegion): array
    {
        $range = $this->matrixRange($q);
        $jobSourceId = $byRegion ? self::jobSourceId($q) : null;
        $prefix = $byRegion ? 'JobsByRegion' : 'JobsBySource';
        $extra = $byRegion ? ['JobSourceId' => $jobSourceId] : [];

        $rows = match ($range['type']) {
            Matrix::YEARLY => $this->db->select(SqlFile::load("{$prefix}.RunYearly"), ['StartYear' => $range['fiscalYearFrom'], 'EndYear' => $range['fiscalYearTo']] + $extra),
            Matrix::MONTHLY => $this->db->select(SqlFile::load("{$prefix}.RunMonthly"), ['StartDate' => $range['start']->format('Y-m-d'), 'EndDate' => $range['end']->format('Y-m-d')] + $extra),
            default => $this->db->select(SqlFile::load("{$prefix}.RunWeekly"), ['Year' => $range['year'], 'Month' => $range['month']] + $extra),
        };

        if ($byRegion) {
            // Real regions are ranked by volume; the catch-all buckets (ListOrder > 1000) stay at the bottom.
            $sortOrder = static fn (array $first): int => (int) $first['SortOrder'] > 1000 ? (int) $first['SortOrder'] : 0;
            $footerLabel = 'TOTAL ALL REGIONS';
        } else {
            $external = (string) $this->db->value('SELECT "GroupName" FROM "JobSources" WHERE "Id" = 2');
            $sortOrder = static fn (array $first): int => (string) $first['Label'] === $external ? 1 : 0;
            $footerLabel = 'TOTAL ALL SOURCES';
        }

        $totalHeading = Matrix::totalHeading($range['type'], $range['start'], $range['end'], new DateTimeImmutable());
        $tables = [];
        $charts = [];
        foreach (['Postings' => 'POSTINGS', 'Vacancies' => 'VACANCIES'] as $column => $title) {
            $pivot = Matrix::pivot($rows, $range['type'], $column);
            $body = Matrix::sort(array_map(static fn (array $row): array => $row + ['sortOrder' => $sortOrder($row['first'])], $pivot['rows']));
            $tables[] = $this->matrixTable($title, $pivot['headings'], $totalHeading, $body, $footerLabel);
            $charts[] = $this->matrixChart('Job ' . strtolower($title), $pivot['headings'], $body, 'stacked');
        }

        $lines = [$this->periodLine($range)];
        if ($byRegion) {
            $lines[] = self::jobSourceLine((int) $jobSourceId);
        }

        return $this->result(self::REPORTS[$byRegion ? 'jobs-by-region' : 'jobs-by-source'], $lines, $tables, $charts);
    }

    // ==================================================== date-range reports

    /** @param array<string,mixed> $q */
    private function jobsByCity(array $q): array
    {
        [$start, $end] = $this->dateRange($q);
        $reportType = self::cityReportType($q);
        $regionId = $this->cityRegion($q, $reportType);
        $jobSourceId = self::jobSourceId($q);

        $rows = $this->db->select(SqlFile::load('JobsByCity.Run'), [
            'StartDate' => $start->format('Y-m-d'),
            'EndDate' => $end->modify('+1 day')->format('Y-m-d'),
            'RegionId' => $regionId,
            'JobSourceId' => $jobSourceId,
        ], self::QUERY_TIMEOUT_SECONDS);

        if ($reportType === 'top10byRegion' || $reportType === 'top20') {
            $rows = array_values(array_filter($rows, static fn (array $r): bool => !in_array($r['City'], self::NON_CITIES, true)));
        }
        if ($reportType === 'top20') {
            $rows = array_slice($rows, 0, 20);
        }

        $numbers = [['label' => 'Job vacancies', 'align' => 'right'], ['label' => 'Job postings', 'align' => 'right']];
        $tables = [];
        if ($reportType === 'top10byRegion') {
            foreach (self::topPerRegion($rows, 'Vacancies') as $region => $cities) {
                $tables[] = [
                    'title' => mb_strtoupper($region),
                    'columns' => [['label' => 'City', 'align' => 'left'], ...$numbers],
                    'rows' => array_map(static fn (array $r): array => [$r['City'], (int) $r['Vacancies'], (int) $r['Postings']], $cities),
                    'footer' => [mb_strtoupper($region) . ' - TOP 10 CITIES BY JOB VACANCIES AND POSTINGS TOTAL', self::sum($cities, 'Vacancies'), self::sum($cities, 'Postings')],
                ];
            }
        } elseif ($reportType === 'all') {
            $tables[] = [
                'title' => null,
                'columns' => [['label' => 'City', 'align' => 'left'], ['label' => 'Region', 'align' => 'left'], ...$numbers],
                'rows' => array_map(static fn (array $r): array => [$r['City'], $r['Region'], (int) $r['Vacancies'], (int) $r['Postings']], $rows),
                'footer' => ['TOTAL', '', self::sum($rows, 'Vacancies'), self::sum($rows, 'Postings')],
            ];
        } else {
            $tables[] = [
                'title' => null,
                'columns' => [['label' => 'City', 'align' => 'left'], ...$numbers],
                'rows' => array_map(static fn (array $r): array => [$r['City'], (int) $r['Vacancies'], (int) $r['Postings']], $rows),
                'footer' => ['TOTAL', self::sum($rows, 'Vacancies'), self::sum($rows, 'Postings')],
            ];
        }

        return $this->result(
            self::REPORTS['jobs-by-city'] . ' – ' . $this->cityTypeTitle($reportType, $regionId),
            [self::dateLine('Date first imported', $start, $end), self::jobSourceLine($jobSourceId)],
            $tables,
            [self::barChart('Top cities by job vacancies', array_slice($rows, 0, 15), 'City', ['Vacancies' => 'Job vacancies', 'Postings' => 'Job postings'])],
            [],
            null,
            ['rowCount' => array_sum(array_map(static fn (array $t): int => count($t['rows']), $tables))],
        );
    }

    /** @param array<string,mixed> $q */
    private function jobSeekersByCity(array $q): array
    {
        $allDates = self::str($q, 'dateType', 'any') !== 'period';
        [$start, $end] = $allDates ? [null, null] : $this->dateRange($q);
        $reportType = self::cityReportType($q);
        $regionId = $this->cityRegion($q, $reportType);

        $rows = $allDates
            ? $this->db->select(SqlFile::load('JobSeekersByCity.Run.1'), ['RegionId' => $regionId], self::QUERY_TIMEOUT_SECONDS)
            : $this->db->select(SqlFile::load('JobSeekersByCity.Run.2'), [
                'StartDate' => $start->format('Y-m-d'),
                'EndDate' => $end->modify('+1 day')->format('Y-m-d'),
                'RegionId' => $regionId,
            ], self::QUERY_TIMEOUT_SECONDS);

        if ($reportType === 'top20') {
            $rows = array_slice(array_values(array_filter($rows, static fn (array $r): bool => $r['Region'] !== 'N/A')), 0, 20);
        }

        $users = ['label' => 'Registered job seekers', 'align' => 'right'];
        $tables = [];
        if ($reportType === 'top10byRegion') {
            foreach (self::topPerRegion($rows, 'Users') as $region => $cities) {
                $tables[] = [
                    'title' => mb_strtoupper($region),
                    'columns' => [['label' => 'City', 'align' => 'left'], $users],
                    'rows' => array_map(static fn (array $r): array => [$r['City'], (int) $r['Users']], $cities),
                    'footer' => [mb_strtoupper($region) . ' - TOP 10 CITIES BY REGISTERED JOB SEEKERS TOTAL', self::sum($cities, 'Users')],
                ];
            }
        } elseif ($reportType === 'region') {
            $tables[] = [
                'title' => null,
                'columns' => [['label' => 'City', 'align' => 'left'], $users],
                'rows' => array_map(static fn (array $r): array => [$r['City'], (int) $r['Users']], $rows),
                'footer' => ['TOTAL', self::sum($rows, 'Users')],
            ];
        } else {
            $tables[] = [
                'title' => null,
                'columns' => [['label' => 'City', 'align' => 'left'], ['label' => 'Region', 'align' => 'left'], $users],
                'rows' => array_map(static fn (array $r): array => [$r['City'], $r['Region'], (int) $r['Users']], $rows),
                'footer' => ['TOTAL', '', self::sum($rows, 'Users')],
            ];
        }

        return $this->result(
            self::REPORTS['job-seekers-by-city'] . ' – ' . $this->cityTypeTitle($reportType, $regionId),
            [self::dateLine('Date registered', $start, $end)],
            $tables,
            [self::barChart('Top cities by registered job seekers', array_slice($rows, 0, 15), 'City', ['Users' => 'Registered job seekers'])],
            [],
            null,
            ['rowCount' => array_sum(array_map(static fn (array $t): int => count($t['rows']), $tables))],
        );
    }

    /** @param array<string,mixed> $q */
    private function jobsByIndustry(array $q): array
    {
        [$start, $end] = $this->dateRange($q);
        $regionId = (int) self::str($q, 'regionId', '0');
        $rows = $this->db->select(SqlFile::load('JobsByIndustry.Run'), [
            'StartDate' => $start->format('Y-m-d'),
            'EndDate' => $end->modify('+1 day')->format('Y-m-d'),
            'RegionId' => $regionId,
        ], self::QUERY_TIMEOUT_SECONDS);

        return $this->result(
            self::REPORTS['jobs-by-industry'],
            [self::dateLine('Date first imported', $start, $end), $this->regionLine($regionId === 0 ? null : $regionId)],
            [[
                'title' => null,
                'columns' => [['label' => 'Industry', 'align' => 'left'], ['label' => 'Job vacancies', 'align' => 'right'], ['label' => 'Job postings', 'align' => 'right']],
                'rows' => array_map(static fn (array $r): array => [$r['Industry'], (int) $r['Vacancies'], (int) $r['Postings']], $rows),
                'footer' => ['TOTAL', self::sum($rows, 'Vacancies'), self::sum($rows, 'Postings')],
            ]],
            [self::barChart('Job vacancies by industry', array_slice($rows, 0, 15), 'Industry', ['Vacancies' => 'Job vacancies', 'Postings' => 'Job postings'])],
            [
                'This report only includes jobs from the National Job Bank.',
                'The National Job Bank industries are slightly different from those used on WorkBC.ca',
            ],
        );
    }

    /** @param array<string,mixed> $q */
    private function nocCodeSummary(array $q): array
    {
        $level = self::str($q, 'nocCategoryLevel', 'all');
        $code = preg_replace('/\D/', '', self::str($q, 'nocCode')) ?? '';
        $errors = [];
        try {
            [$start, $end] = $this->dateRange($q);
        } catch (HttpException $e) {
            $errors = $e->fieldErrors;
        }
        if (isset(self::NOC_LEVELS[$level]) && $code === '') {
            $errors['nocCode'] = 'Select an option';
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        if (!isset(self::NOC_LEVELS[$level])) {
            $level = 'all';
            $code = '';
        }
        $jobSourceId = self::jobSourceId($q);
        $showZeroes = in_array(strtolower(self::str($q, 'showZeroes')), ['1', 'true', 'on'], true);

        $rows = $this->nocRows($start, $end, $code, $jobSourceId);
        $rows = array_values(array_filter(
            $rows,
            static fn (array $r): bool => $level === 'unit' || $showZeroes || (int) $r['Vacancies'] > 0,
        ));

        $categoryLine = ['label' => 'NOC category', 'value' => 'All NOC codes'];
        if ($level !== 'all') {
            $categoryLine = ['label' => self::NOC_LEVELS[$level], 'value' => $this->nocCategoryName($level, $code)];
        }

        return $this->result(
            self::REPORTS['noc-code-summary'],
            [self::dateLine('Date first imported', $start, $end), self::jobSourceLine($jobSourceId), $categoryLine],
            [$this->nocTable($rows)],
            [self::barChart('Top NOC codes by job vacancies', array_slice($rows, 0, 15), 'NocCode2021', ['Vacancies' => 'Job vacancies', 'Postings' => 'Job postings'], 'NocTitle')],
            [],
            null,
            ['rowCount' => count($rows)],
        );
    }

    /** @param array<string,mixed> $q */
    private function top20NocCodes(array $q): array
    {
        [$start, $end] = $this->dateRange($q);
        $jobSourceId = self::jobSourceId($q);
        $rows = array_values(array_filter(
            array_slice($this->nocRows($start, $end, '', $jobSourceId), 0, 20),
            static fn (array $r): bool => (int) $r['Vacancies'] > 0,
        ));

        return $this->result(
            self::REPORTS['top-20-noc-codes'],
            [self::dateLine('Date first imported', $start, $end), self::jobSourceLine($jobSourceId)],
            [$this->nocTable($rows)],
            [self::barChart('Top 20 NOC codes by job vacancies', $rows, 'NocCode2021', ['Vacancies' => 'Job vacancies', 'Postings' => 'Job postings'], 'NocTitle')],
        );
    }

    /** @param array<string,mixed> $q */
    private function jobSeekerDetail(array $q): array
    {
        [$start, $end] = $this->detailRange($q);
        $params = self::detailParams($start, $end);
        $rows = $this->db->select(SqlFile::load('JobSeekerDetail.Run'), $params + ['MaxRows' => self::DETAIL_SCREEN_ROWS], self::QUERY_TIMEOUT_SECONDS);
        $count = (int) $this->db->value(SqlFile::load('JobSeekerDetail.Count'), $params);

        $warning = $count > self::DETAIL_SCREEN_ROWS
            ? sprintf('Showing the first %s of %s job seekers. Use "Export all to Excel" to get the full list.', number_format(self::DETAIL_SCREEN_ROWS), number_format($count))
            : null;

        return $this->result(
            self::REPORTS['job-seeker-detail'],
            [self::dateLine('Date registered', $start, $end)],
            [[
                'title' => null,
                'columns' => array_map(static fn (string $label): array => ['label' => $label, 'align' => 'left'], self::DETAIL_COLUMNS),
                'rows' => array_map(static fn (array $r): array => self::detailCells($r, 'Y-m-d', ', '), $rows),
                'footer' => null,
            ]],
            [],
            [],
            null,
            ['rowCount' => count($rows), 'totalCount' => $count, 'warning' => $warning, 'fullExport' => true],
        );
    }

    private const DETAIL_COLUMNS = [
        'Status', 'First Name', 'Last Name', 'Email', 'Location', 'Date Registered', 'Last Updated Date',
        'Employment Groups', 'Job Alerts', 'Saved Jobs', 'Saved Career Profiles', 'Saved Industry Profiles',
    ];

    /**
     * Full Job Seeker Detail export (up to a million rows), written row by row to a temporary .xlsx.
     *
     * @param array<string,mixed> $q
     * @return array{path:string, filename:string}
     */
    public function jobSeekerDetailExcel(array $q): array
    {
        [$start, $end] = $this->detailRange($q);
        $line = self::dateLine('Date registered', $start, $end);

        $xlsx = new XlsxWriter('Sheet1', [14, 20, 20, 30, 44, 22, 22, 25, 20, 20, 20, 20]);
        $xlsx->addRow(['Job Seeker Detail Report: ' . date('Y-m-d g:i:s A')], true);
        $xlsx->addRow(["{$line['label']}: {$line['value']}"]);
        $xlsx->addRow(self::DETAIL_COLUMNS, true);
        $this->db->each(
            SqlFile::load('JobSeekerDetail.Run'),
            self::detailParams($start, $end) + ['MaxRows' => self::DETAIL_EXCEL_ROWS],
            static function (array $row) use ($xlsx): void {
                $xlsx->addRow(self::detailCells($row, 'm/d/Y h:i:s A', "\r\n"));
            },
        );

        return ['path' => $xlsx->save(), 'filename' => 'Job Seeker Detail ' . date('Y-m-d gis A') . '.xlsx'];
    }

    // ============================================================== helpers

    /**
     * Reads and validates the yearly / monthly / weekly period picker, and makes sure the WeeklyPeriods
     * dimension rows exist for it (the report SQL joins on them).
     *
     * @param array<string,mixed> $q
     * @return array{type:string, start:DateTimeImmutable, end:DateTimeImmutable, fiscalYearFrom:int, fiscalYearTo:int, year:int, month:int}
     */
    private function matrixRange(array $q): array
    {
        $now = new DateTimeImmutable();
        $type = self::str($q, 'dateType', Matrix::MONTHLY);
        $thisFiscalYear = (int) $now->format('n') <= 3 ? (int) $now->format('Y') : (int) $now->format('Y') + 1;
        $range = ['type' => $type, 'fiscalYearFrom' => 0, 'fiscalYearTo' => 0, 'year' => 0, 'month' => 0];

        if ($type === Matrix::YEARLY) {
            $from = self::intIn($q, 'fiscalYearFrom', $thisFiscalYear, 2000, 2200);
            $to = self::intIn($q, 'fiscalYearTo', $thisFiscalYear, 2000, 2200);
            if ($from > $to) {
                throw HttpException::validation(['fiscalYearFrom' => 'From Date is after To Date.']);
            }
            $range['fiscalYearFrom'] = $from;
            $range['fiscalYearTo'] = $to;
            $range['start'] = new DateTimeImmutable(sprintf('%04d-04-01', $from - 1));
            $range['end'] = new DateTimeImmutable(sprintf('%04d-03-31', $to));
        } elseif ($type === Matrix::WEEKLY) {
            $year = self::intIn($q, 'weeklyYear', (int) $now->format('Y'), 2000, 2200);
            $month = self::intIn($q, 'weeklyMonth', (int) $now->format('n'), 1, 12);
            $start = new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month));
            if ($start > $now) {
                throw HttpException::validation(['weeklyMonth' => 'Future dates cannot be reported on. Please select a new date range.']);
            }
            $range['year'] = $year;
            $range['month'] = $month;
            $range['start'] = $start;
            $range['end'] = $start->modify('last day of this month');
        } else {
            $range['type'] = Matrix::MONTHLY;
            $defaultStart = $now->modify('first day of this month')->modify('-11 months');
            $start = new DateTimeImmutable(sprintf(
                '%04d-%02d-01',
                self::intIn($q, 'monthlyStartYear', (int) $defaultStart->format('Y'), 2000, 2200),
                self::intIn($q, 'monthlyStartMonth', (int) $defaultStart->format('n'), 1, 12),
            ));
            $endMonth = new DateTimeImmutable(sprintf(
                '%04d-%02d-01',
                self::intIn($q, 'monthlyEndYear', (int) $now->format('Y'), 2000, 2200),
                self::intIn($q, 'monthlyEndMonth', (int) $now->format('n'), 1, 12),
            ));
            if ($start > $endMonth) {
                throw HttpException::validation(['monthlyStartMonth' => 'From Date is after To Date.']);
            }
            if ($endMonth > $now && self::str($q, 'monthlyRangeType', 'p12') === 'custom') {
                throw HttpException::validation(['monthlyStartMonth' => 'Future dates cannot be reported on. Please select a new date range.']);
            }
            if ($start->modify('+11 months') < $endMonth) {
                throw HttpException::validation(['monthlyStartMonth' => 'Period cannot exceed 12 months.']);
            }
            $range['start'] = $start;
            $range['end'] = $endMonth->modify('last day of this month');
        }

        $this->ensureWeeklyPeriodsExist($range['start'], $range['end']);

        return $range;
    }

    private function ensureWeeklyPeriodsExist(DateTimeImmutable $start, DateTimeImmutable $end): void
    {
        $existing = [];
        $rows = $this->db->select(
            'SELECT "CalendarYear", "CalendarMonth", "WeekOfMonth" FROM "WeeklyPeriods" WHERE "CalendarYear" BETWEEN :from AND :to',
            ['from' => (int) $start->format('Y'), 'to' => (int) $end->format('Y')],
        );
        foreach ($rows as $row) {
            $existing["{$row['CalendarYear']}-{$row['CalendarMonth']}-{$row['WeekOfMonth']}"] = true;
        }
        foreach (Matrix::weeklyPeriods($start, $end) as $period) {
            if (isset($existing["{$period['year']}-{$period['month']}-{$period['week']}"])) {
                continue;
            }
            $this->db->execute(
                'INSERT INTO "WeeklyPeriods" ("CalendarYear", "CalendarMonth", "FiscalYear", "WeekOfMonth", "WeekStartDate", "WeekEndDate",
                                              "IsEndOfMonth", "IsEndOfFiscalYear")
                 SELECT :year, :month, :fiscal, :week, :start, :end, :eom, :eofy
                  WHERE NOT EXISTS (SELECT 1 FROM "WeeklyPeriods" WHERE "CalendarYear" = :year AND "CalendarMonth" = :month AND "WeekOfMonth" = :week)',
                [
                    'year' => $period['year'], 'month' => $period['month'], 'fiscal' => $period['fiscalYear'], 'week' => $period['week'],
                    'start' => $period['start'], 'end' => $period['end'], 'eom' => $period['endOfMonth'], 'eofy' => $period['endOfFiscalYear'],
                ],
            );
        }
    }

    /** The stats job's "total to date" marker: which weekly period is current and when it was calculated. */
    private function totalToDateControl(): ?array
    {
        return $this->db->first(
            'SELECT "WeeklyPeriodId", "DateCalculated" FROM "ReportPersistenceControl"
              WHERE "TableName" = \'JobSeekerStats\' AND "IsTotalToDate" = true LIMIT 1',
        );
    }

    /**
     * @param list<array<string,mixed>> $body pivot rows
     * @return array<string,mixed>
     */
    private function matrixTable(?string $title, array $headings, string $totalHeading, array $body, ?string $footerLabel): array
    {
        $columns = [['label' => '', 'align' => 'left']];
        foreach ([...$headings, $totalHeading] as $heading) {
            $columns[] = ['label' => $heading, 'align' => 'right'];
        }

        return [
            'title' => $title,
            'columns' => $columns,
            'rows' => array_map(static fn (array $row): array => [$row['label'], ...$row['values'], $row['total']], $body),
            'footer' => $footerLabel === null ? null : [$footerLabel, ...Matrix::footer($body, count($headings))],
        ];
    }

    /**
     * @param list<array<string,mixed>> $body pivot rows
     * @return array<string,mixed>
     */
    private function matrixChart(string $title, array $headings, array $body, string $type): array
    {
        $body = array_slice($body, 0, 10);
        $data = [];
        foreach ($headings as $i => $heading) {
            $point = ['name' => $heading];
            foreach ($body as $n => $row) {
                $point["s{$n}"] = $row['values'][$i] ?? 0;
            }
            $data[] = $point;
        }

        return [
            'title' => $title,
            'type' => $type,
            'series' => array_map(static fn (int $n, array $row): array => ['key' => "s{$n}", 'label' => $row['label']], array_keys($body), $body),
            'data' => $data,
        ];
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @param array<string,string> $series column => legend label
     * @return array<string,mixed>
     */
    private static function barChart(string $title, array $rows, string $nameColumn, array $series, ?string $detailColumn = null): array
    {
        return [
            'title' => $title,
            'type' => 'hbar',
            'series' => array_map(static fn (string $key, string $label): array => ['key' => $key, 'label' => $label], array_keys($series), $series),
            'data' => array_map(static function (array $row) use ($nameColumn, $series, $detailColumn): array {
                $point = ['name' => (string) $row[$nameColumn]];
                if ($detailColumn !== null) {
                    $point['detail'] = (string) $row[$detailColumn];
                }
                foreach (array_keys($series) as $key) {
                    $point[$key] = (int) $row[$key];
                }

                return $point;
            }, $rows),
        ];
    }

    /**
     * @param list<array{label:string, value:string}> $headerLines
     * @param list<array<string,mixed>> $tables
     * @param list<array<string,mixed>> $charts
     * @param list<string> $notes
     * @param array<string,mixed> $extra
     * @return array<string,mixed>
     */
    private function result(string $title, array $headerLines, array $tables, array $charts = [], array $notes = [], ?DateTimeImmutable $reportDate = null, array $extra = []): array
    {
        $headerLines[] = ['label' => 'Report date', 'value' => ($reportDate ?? new DateTimeImmutable())->format('Y-m-d g:i A') . ' PT'];

        return $extra + [
            'title' => $title,
            'headerLines' => $headerLines,
            'tables' => $tables,
            'charts' => array_values(array_filter($charts, static fn (array $c): bool => $c['data'] !== [] && $c['series'] !== [])),
            'notes' => $notes,
            'rowCount' => null,
            'totalCount' => null,
            'warning' => null,
            'fullExport' => false,
        ];
    }

    /**
     * From / To date pickers of the simple reports. Defaults to the last 30 days.
     *
     * @param array<string,mixed> $q
     * @return array{0:DateTimeImmutable, 1:DateTimeImmutable}
     */
    private function dateRange(array $q): array
    {
        $hasStart = self::str($q, 'startDate') !== '';
        $hasEnd = self::str($q, 'endDate') !== '';
        if (!$hasStart && !$hasEnd) {
            $today = new DateTimeImmutable('today');

            return [$today->modify('-29 days'), $today];
        }
        $start = self::date(self::str($q, 'startDate'));
        $end = self::date(self::str($q, 'endDate'));
        if ($start === null || $end === null) {
            throw HttpException::validation(['startDate' => 'From and To are both required.']);
        }
        if ($start > $end) {
            throw HttpException::validation(['startDate' => 'Must be before To.', 'endDate' => 'Must be after From.']);
        }

        return [$start, $end];
    }

    /**
     * @param array<string,mixed> $q
     * @return array{0:?DateTimeImmutable, 1:?DateTimeImmutable} both null = all dates
     */
    private function detailRange(array $q): array
    {
        return self::str($q, 'dateType', 'any') === 'period' ? $this->dateRange($q) : [null, null];
    }

    /** @return array{StartDate:?string, EndDate:?string} */
    private static function detailParams(?DateTimeImmutable $start, ?DateTimeImmutable $end): array
    {
        return ['StartDate' => $start?->format('Y-m-d'), 'EndDate' => $end?->modify('+1 day')->format('Y-m-d')];
    }

    /**
     * @param array<string,mixed> $r JobSeekerDetail.Run row
     * @return list<string>
     */
    private static function detailCells(array $r, string $dateFormat, string $groupSeparator): array
    {
        $location = [];
        if ($r['City'] !== null) {
            $location[] = $r['City'];
            if ($r['Region'] !== null) {
                $location[] = $r['Region'];
            }
        } elseif ($r['Province'] !== null) {
            $location[] = $r['Province'];
        }
        if ($r['Country'] !== null) {
            $location[] = $r['Country'];
        }
        $groups = [];
        foreach ([
            'IsApprentice' => 'Apprentice', 'IsIndigenousPerson' => 'Indigenous person', 'IsMatureWorker' => 'Mature',
            'IsNewImmigrant' => 'Newcomer to BC', 'IsPersonWithDisability' => 'Person with a disability', 'IsStudent' => 'Student',
            'IsVeteran' => 'Veteran', 'IsVisibleMinority' => 'Visible minority', 'IsYouth' => 'Youth',
        ] as $column => $label) {
            if ($r[$column]) {
                $groups[] = $label;
            }
        }
        $date = static fn (mixed $value): string => $value === null ? '' : date($dateFormat, strtotime((string) $value));
        $yesNo = static fn (mixed $value): string => $value ? 'Yes' : 'No';

        return [
            JobSeekerService::STATUS_NAMES[(int) $r['AccountStatus']] ?? (string) $r['AccountStatus'],
            (string) ($r['FirstName'] ?? ''),
            (string) ($r['LastName'] ?? ''),
            (string) ($r['Email'] ?? ''),
            implode(', ', $location),
            $date($r['DateRegistered']),
            $date($r['LastModified']),
            implode($groupSeparator, $groups),
            $yesNo($r['HasJobAlerts']),
            $yesNo($r['HasSavedJobs']),
            $yesNo($r['HasSavedCareerProfiles']),
            $yesNo($r['HasSavedIndustryProfiles']),
        ];
    }

    /** @return list<array<string,mixed>> */
    private function nocRows(DateTimeImmutable $start, DateTimeImmutable $end, string $codeStartsWith, int $jobSourceId): array
    {
        // $codeStartsWith is digits only (callers strip everything else), so it is safe to inline.
        $predicate = $codeStartsWith === '' ? '' : "WHERE nc.\"Code\" LIKE '" . preg_replace('/\D/', '', $codeStartsWith) . "%'";

        return $this->db->select(
            SqlFile::load('JobsByNocCode.Run', ['categoryPredicate' => $predicate]),
            ['StartDate' => $start->format('Y-m-d'), 'EndDate' => $end->modify('+1 day')->format('Y-m-d'), 'JobSourceId' => $jobSourceId],
            self::QUERY_TIMEOUT_SECONDS,
        );
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @return array<string,mixed>
     */
    private function nocTable(array $rows): array
    {
        return [
            'title' => null,
            'columns' => [
                ['label' => 'NOC code', 'align' => 'left'], ['label' => 'NOC title', 'align' => 'left'],
                ['label' => 'Job vacancies', 'align' => 'right'], ['label' => 'Job postings', 'align' => 'right'],
            ],
            'rows' => array_map(static fn (array $r): array => [(string) $r['NocCode2021'], (string) $r['NocTitle'], (int) $r['Vacancies'], (int) $r['Postings']], $rows),
            'footer' => ['TOTAL', '', self::sum($rows, 'Vacancies'), self::sum($rows, 'Postings')],
        ];
    }

    private function nocCategoryName(string $level, string $code): string
    {
        $name = $level === 'unit'
            ? $this->db->value('SELECT "Code" || \' – \' || "Title" FROM "NocCodes2021" WHERE "Code" = :code', ['code' => $code])
            : $this->db->value('SELECT "CategoryCode" || \' – \' || "Title" FROM "NocCategories2021" WHERE "CategoryCode" = :code', ['code' => $code]);

        return $name === null ? $code : (string) $name;
    }

    /**
     * Groups city rows by region, keeps the ten biggest cities of each and orders regions by that top-ten sum.
     *
     * @param list<array<string,mixed>> $rows already ordered biggest first
     * @return array<string, list<array<string,mixed>>>
     */
    private static function topPerRegion(array $rows, string $column): array
    {
        $regions = [];
        foreach ($rows as $row) {
            $region = (string) $row['Region'];
            if (count($regions[$region] ?? []) < 10) {
                $regions[$region][] = $row;
            }
        }
        uasort($regions, static fn (array $a, array $b): int => self::sum($b, $column) <=> self::sum($a, $column));

        return $regions;
    }

    /** @param array<string,mixed> $q */
    private static function cityReportType(array $q): string
    {
        $type = self::str($q, 'reportType', 'top20');

        return in_array($type, ['top20', 'all', 'region', 'top10byRegion'], true) ? $type : 'top20';
    }

    /** @param array<string,mixed> $q */
    private function cityRegion(array $q, string $reportType): int
    {
        if ($reportType !== 'region') {
            return 0;
        }
        $regionId = (int) self::str($q, 'regionId', '0');
        if ($regionId === 0 || $this->lookups->regionName($regionId) === null) {
            throw HttpException::validation(['regionId' => 'Region is required.']);
        }

        return $regionId;
    }

    private function cityTypeTitle(string $reportType, int $regionId): string
    {
        return match ($reportType) {
            'region' => 'All cities in ' . $this->lookups->regionName($regionId),
            'top20' => 'Top 20 cities',
            'top10byRegion' => 'Top 10 cities in each region',
            default => 'All cities',
        };
    }

    /** @param array{type:string, start:DateTimeImmutable, end:DateTimeImmutable, fiscalYearFrom:int, fiscalYearTo:int} $range */
    private function periodLine(array $range): array
    {
        $fy = static fn (int $year): string => 'FY-' . ($year - 1) . '/' . sprintf('%02d', $year - 2000);
        $value = match ($range['type']) {
            Matrix::YEARLY => $range['fiscalYearFrom'] === $range['fiscalYearTo']
                ? $fy($range['fiscalYearFrom'])
                : 'From ' . $fy($range['fiscalYearFrom']) . ' to ' . $fy($range['fiscalYearTo']),
            Matrix::MONTHLY => 'Monthly from ' . $range['start']->format('F Y') . ' to ' . $range['end']->format('F Y'),
            default => 'Weekly for ' . $range['start']->format('F Y'),
        };

        return ['label' => 'Reporting period', 'value' => $value];
    }

    /** @return array{label:string, value:string} */
    private function regionLine(?int $regionId): array
    {
        return ['label' => 'Region', 'value' => $regionId === null ? 'All Regions' : ($this->lookups->regionName($regionId) ?? 'All Regions')];
    }

    /** @return array{label:string, value:string} */
    private static function jobSourceLine(int $jobSourceId): array
    {
        return ['label' => 'Job source', 'value' => match ($jobSourceId) {
            JobService::SOURCE_FEDERAL => 'Only National Job Bank Jobs',
            JobService::SOURCE_EXTERNAL => 'Only External Jobs',
            default => 'All',
        }];
    }

    /** @return array{label:string, value:string} */
    private static function dateLine(string $label, ?DateTimeImmutable $start, ?DateTimeImmutable $end): array
    {
        return ['label' => $label, 'value' => $start === null || $end === null ? 'All dates' : $start->format('Y-m-d') . ' to ' . $end->format('Y-m-d')];
    }

    private static function nextRefresh(?DateTimeImmutable $calculated): string
    {
        if ($calculated === null) {
            return '';
        }
        $seconds = $calculated->modify('+12 hours')->getTimestamp() - time();
        if ($seconds <= 0) {
            return ' (update overdue)';
        }

        return sprintf(' (next update %d hrs. %d min.)', intdiv($seconds, 3600), intdiv($seconds % 3600, 60));
    }

    /** @param array<string,mixed> $q */
    private static function jobSourceId(array $q): int
    {
        $id = (int) self::str($q, 'jobSourceId', '0');

        return in_array($id, [JobService::SOURCE_FEDERAL, JobService::SOURCE_EXTERNAL], true) ? $id : 0;
    }

    /** @param list<array<string,mixed>> $rows */
    private static function sum(array $rows, string $column): int
    {
        return (int) array_sum(array_column($rows, $column));
    }

    /** @param array<string,mixed> $q */
    private static function str(array $q, string $key, string $default = ''): string
    {
        $value = $q[$key] ?? null;

        return is_scalar($value) && trim((string) $value) !== '' ? trim((string) $value) : $default;
    }

    /** @param array<string,mixed> $q */
    private static function intIn(array $q, string $key, int $default, int $min, int $max): int
    {
        $raw = self::str($q, $key);
        if ($raw === '' || !ctype_digit($raw)) {
            return $default;
        }

        return max($min, min($max, (int) $raw));
    }

    private static function date(string $value): ?DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value ? $date : null;
    }
}
