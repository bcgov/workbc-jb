<?php

declare(strict_types=1);

/**
 * Dependency-free test runner for the parts that need no database or API.
 * No composer install needed:  php tests/run_tests.php
 */

use WorkBC\JobImporter\Service\JobImportService;

require dirname(__DIR__) . '/src/Service/JobImportService.php';

// The containers run on America/Vancouver, which is UTC-7 all year. The fixed
// zone gives the same result on a machine whose zone database still has B.C.
// switching to UTC-8 in winter.
date_default_timezone_set('Etc/GMT+7');

$passed = 0;
$failed = 0;
$check = static function (string $name, mixed $expected, mixed $actual) use (&$passed, &$failed): void {
    if ($expected === $actual) {
        $passed++;

        return;
    }
    $failed++;
    echo "FAIL {$name}\n  expected: " . var_export($expected, true) . "\n  actual:   " . var_export($actual, true) . "\n";
};

$posted = static fn (array $job): string => JobImportService::postedDate($job);

// ---- postedDate sent as a day only (00:00:00.000Z): kept as that day
$check('day only', '2026-12-14 00:00:00', $posted([
    'postedDate' => '2026-12-14T00:00:00.000Z',
    'createdAt' => '2026-12-08T01:50:06.724Z',
    'updatedAt' => '2026-12-16T13:29:19.242Z',
]));
$check('day only, no milliseconds', '2026-12-14 00:00:00', $posted(['postedDate' => '2026-12-14T00:00:00Z']));
$check('day only, bare date', '2026-12-14 00:00:00', $posted(['postedDate' => '2026-12-14']));
$check('day only, first day of the year', '2027-01-01 00:00:00', $posted(['postedDate' => '2027-01-01T00:00:00.000Z']));

// ---- postedDate sent as a real timestamp: converted to Pacific time
$check('timestamp', '2026-12-17 22:00:28', $posted([
    'postedDate' => '2026-12-18T05:00:28.576Z',
    'createdAt' => '2026-12-18T05:22:19.172Z',
]));
$check('on the hour, not midnight', '2026-12-17 22:00:00', $posted(['postedDate' => '2026-12-18T05:00:00.000Z']));
$check('B.C. midnight sent as a timestamp', '2026-12-18 00:00:00', $posted(['postedDate' => '2026-12-18T07:00:00.000Z']));
$check('one millisecond past midnight', '2026-12-17 17:00:00', $posted(['postedDate' => '2026-12-18T00:00:00.001Z']));
$check('offset other than Z', '2026-12-17 22:00:28', $posted(['postedDate' => '2026-12-17T22:00:28-07:00']));
$check('midnight in another zone is a timestamp', '2026-12-13 11:30:00', $posted(['postedDate' => '2026-12-14T00:00:00+05:30']));
$check('midnight UTC written with an offset is a day', '2026-12-14 00:00:00', $posted(['postedDate' => '2026-12-13T17:00:00-07:00']));

// ---- no postedDate: createdAt, always a timestamp
$check('no postedDate', '2026-12-07 18:50:06', $posted(['createdAt' => '2026-12-08T01:50:06.724Z']));
$check('null postedDate', '2026-12-07 18:50:06', $posted(['postedDate' => null, 'createdAt' => '2026-12-08T01:50:06.724Z']));
$check('createdAt at midnight stays a timestamp', '2026-12-07 17:00:00', $posted(['createdAt' => '2026-12-08T00:00:00.000Z']));

// ---- nothing usable: now
$before = date('Y-m-d H:i:s');
$none = $posted([]);
$check('no dates: now', true, $none >= $before && $none <= date('Y-m-d H:i:s'));

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
