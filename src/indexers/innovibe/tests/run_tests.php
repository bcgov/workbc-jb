<?php

declare(strict_types=1);

/**
 * Dependency-free test runner for the parts that need no database or
 * OpenSearch. No composer install needed:  php tests/run_tests.php
 */

use WorkBC\InnovibeJobIndexer\Json\InnovibeDocumentMapper;

require dirname(__DIR__) . '/src/Json/InnovibeDocumentMapper.php';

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

$dates = static fn (array $job): array => InnovibeDocumentMapper::jobDates($job, 90);

/** What the site shows for a stored date: BcTime in WorkBC.Web moves it from UTC to UTC-7. */
$shown = static fn (string $stored): string => (new DateTimeImmutable($stored . 'Z'))
    ->setTimezone(new DateTimeZone('-07:00'))
    ->format('Y-m-d H:i:s');

/**
 * The "Today" filter on a given B.C. day:
 * { "gte": "now/d", "lt": "now+1d/d", "time_zone": "-07:00" }.
 */
$inToday = static function (string $stored, string $bcDay): bool {
    $posted = new DateTimeImmutable($stored . 'Z');
    $from = new DateTimeImmutable($bcDay . 'T00:00:00-07:00');

    return $posted >= $from && $posted < $from->modify('+1 day');
};

// ---- postedDate sent as a day only (00:00:00.000Z): the day is a B.C. day
$dayOnly = $dates([
    'postedDate' => '2026-12-14T00:00:00.000Z',
    'createdAt' => '2026-12-08T01:50:06.724Z',
    'updatedAt' => '2026-12-16T13:29:19.242Z',
]);
$check('day only: DatePosted is B.C. midnight of that day', '2026-12-14T07:00:00', $dayOnly['DatePosted']);
$check('day only: LastUpdated is updatedAt', '2026-12-16T13:29:19', $dayOnly['LastUpdated']);
$check('day only: ExpireDate is updatedAt + 90 days', '2027-03-16T13:29:19', $dayOnly['ExpireDate']);
$check('day only: the site shows the day the feed sent', '2026-12-14 00:00:00', $shown($dayOnly['DatePosted']));
$check('day only: in Today on its own day', true, $inToday($dayOnly['DatePosted'], '2026-12-14'));
$check('day only: not in Today the day before', false, $inToday($dayOnly['DatePosted'], '2026-12-13'));
$check('day only: not in Today the day after', false, $inToday($dayOnly['DatePosted'], '2026-12-15'));

$check('day only, no milliseconds', '2026-12-14T07:00:00', $dates(['postedDate' => '2026-12-14T00:00:00Z'])['DatePosted']);
$check('day only, bare date', '2026-12-14T07:00:00', $dates(['postedDate' => '2026-12-14'])['DatePosted']);
$check('day only, first day of the year', '2027-01-01T07:00:00', $dates(['postedDate' => '2027-01-01T00:00:00.000Z'])['DatePosted']);

// ---- postedDate sent as a real timestamp: stored as sent
$timestamp = $dates([
    'postedDate' => '2026-12-18T05:00:28.576Z',
    'createdAt' => '2026-12-18T05:22:19.172Z',
    'updatedAt' => '2026-12-18T05:22:19.172Z',
]);
$check('timestamp: DatePosted as sent', '2026-12-18T05:00:28', $timestamp['DatePosted']);
$check('timestamp: LastUpdated as sent', '2026-12-18T05:22:19', $timestamp['LastUpdated']);
$check('timestamp: ExpireDate is updatedAt + 90 days', '2027-03-18T05:22:19', $timestamp['ExpireDate']);
$check('timestamp: 10 pm on the 17th in B.C.', '2026-12-17 22:00:28', $shown($timestamp['DatePosted']));
$check('timestamp: not in Today on the 18th', false, $inToday($timestamp['DatePosted'], '2026-12-18'));
$check('timestamp: in Today on the 17th', true, $inToday($timestamp['DatePosted'], '2026-12-17'));

$check('on the hour, not midnight', '2026-12-18T05:00:00', $dates(['postedDate' => '2026-12-18T05:00:00.000Z'])['DatePosted']);
$check('B.C. midnight sent as a timestamp', '2026-12-18T07:00:00', $dates(['postedDate' => '2026-12-18T07:00:00.000Z'])['DatePosted']);
$check('one millisecond past midnight', '2026-12-18T00:00:00', $dates(['postedDate' => '2026-12-18T00:00:00.001Z'])['DatePosted']);
$check('offset other than Z', '2026-12-18T05:00:28', $dates(['postedDate' => '2026-12-17T22:00:28-07:00'])['DatePosted']);
$check('midnight in another zone is a timestamp', '2026-12-13T18:30:00', $dates(['postedDate' => '2026-12-14T00:00:00+05:30'])['DatePosted']);
$check('midnight UTC written with an offset is a day', '2026-12-14T07:00:00', $dates(['postedDate' => '2026-12-13T17:00:00-07:00'])['DatePosted']);

// ---- no postedDate: createdAt, always a timestamp
$created = $dates(['createdAt' => '2026-12-08T01:50:06.724Z', 'updatedAt' => '2026-12-16T13:29:19.242Z']);
$check('no postedDate: DatePosted is createdAt', '2026-12-08T01:50:06', $created['DatePosted']);
$check('no postedDate: LastUpdated is updatedAt', '2026-12-16T13:29:19', $created['LastUpdated']);
$check('null postedDate: DatePosted is createdAt', '2026-12-08T01:50:06', $dates(['postedDate' => null, 'createdAt' => '2026-12-08T01:50:06.724Z'])['DatePosted']);
$check('createdAt at midnight stays a timestamp', '2026-12-08T00:00:00', $dates(['createdAt' => '2026-12-08T00:00:00.000Z'])['DatePosted']);

// ---- LastUpdated is never earlier than DatePosted
$early = $dates(['postedDate' => '2026-12-14T00:00:00.000Z', 'updatedAt' => '2026-12-14T03:26:33.000Z']);
$check('scraped the evening before: DatePosted', '2026-12-14T07:00:00', $early['DatePosted']);
$check('scraped the evening before: LastUpdated raised to DatePosted', '2026-12-14T07:00:00', $early['LastUpdated']);
$check('scraped the evening before: ExpireDate still from updatedAt', '2027-03-14T03:26:33', $early['ExpireDate']);

$noUpdate = $dates(['postedDate' => '2026-12-14T00:00:00.000Z']);
$check('no updatedAt: LastUpdated is DatePosted', '2026-12-14T07:00:00', $noUpdate['LastUpdated']);
$check('no updatedAt: ExpireDate from the day as sent', '2027-03-14T00:00:00', $noUpdate['ExpireDate']);

$stale = $dates(['postedDate' => '2026-12-18T05:00:28.576Z', 'updatedAt' => '2026-12-01T10:00:00.000Z']);
$check('updatedAt before a timestamp postedDate: LastUpdated raised', '2026-12-18T05:00:28', $stale['LastUpdated']);
$check('updatedAt before a timestamp postedDate: ExpireDate from updatedAt', '2027-03-01T10:00:00', $stale['ExpireDate']);

// ---- nothing usable: now
$before = time();
$none = $dates([]);
$after = time();
$nowStamp = (new DateTimeImmutable($none['DatePosted'] . 'Z'))->getTimestamp();
$check('no dates: DatePosted is now', true, $nowStamp >= $before && $nowStamp <= $after);
$check('no dates: LastUpdated is DatePosted', $none['DatePosted'], $none['LastUpdated']);

$garbage = $dates(['postedDate' => 'not a date', 'updatedAt' => '2026-12-16T13:29:19.242Z']);
$garbageStamp = (new DateTimeImmutable($garbage['DatePosted'] . 'Z'))->getTimestamp();
$check('unreadable postedDate: DatePosted is now', true, $garbageStamp >= $after && $garbageStamp <= time());

$check('ExpireDate uses the configured number of days', '2026-12-26T13:29:19', InnovibeDocumentMapper::jobDates(['postedDate' => '2026-12-14T00:00:00.000Z', 'updatedAt' => '2026-12-16T13:29:19.242Z'], 10)['ExpireDate']);

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
