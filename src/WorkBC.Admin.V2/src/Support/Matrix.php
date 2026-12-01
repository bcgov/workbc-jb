<?php

declare(strict_types=1);

namespace WorkBC\AdminV2\Support;

use DateTimeImmutable;

/**
 * Pivot helpers for the "matrix" reports (one row per label, one column per fiscal year / month / week).
 * Pure functions – no database access – so they can be unit tested.
 */
final class Matrix
{
    public const YEARLY = 'yearly';
    public const MONTHLY = 'monthly';
    public const WEEKLY = 'weekly';

    /**
     * Pivots SQL rows (one per label per period) into one row per label.
     *
     * @param list<array<string,mixed>> $rows SQL rows with Label plus the period columns for $type
     * @param string $valueColumn column holding the number to pivot
     * @return array{periods: list<int>, headings: list<string>, rows: list<array{label:string, values:list<int>, total:int, first:array<string,mixed>}>}
     */
    public static function pivot(array $rows, string $type, string $valueColumn): array
    {
        $periods = [];
        foreach ($rows as $row) {
            $periods[self::periodKey($row, $type)] = true;
        }
        $periods = array_keys($periods);
        sort($periods);
        $index = array_flip($periods);

        $byLabel = [];
        foreach ($rows as $row) {
            $label = (string) $row['Label'];
            if (!isset($byLabel[$label])) {
                $byLabel[$label] = ['label' => $label, 'values' => array_fill(0, count($periods), 0), 'total' => 0, 'first' => $row];
            }
            $byLabel[$label]['values'][$index[self::periodKey($row, $type)]] = (int) $row[$valueColumn];
        }
        foreach ($byLabel as &$entry) {
            // Running totals (e.g. "registered users") are not additive: the period total is the latest value.
            $isTotal = (bool) ($entry['first']['IsTotal'] ?? false);
            $entry['total'] = $isTotal ? (int) (end($entry['values']) ?: 0) : array_sum($entry['values']);
        }
        unset($entry);

        $monthName = $rows === [] ? '' : self::monthAbbreviation((int) ($rows[0]['CalendarMonth'] ?? 1));
        $daysInMonth = $rows === [] || $type !== self::WEEKLY
            ? 31
            : (int) (new DateTimeImmutable(sprintf('%04d-%02d-01', (int) $rows[0]['CalendarYear'], (int) $rows[0]['CalendarMonth'])))->format('t');

        return [
            'periods' => $periods,
            'headings' => array_map(static fn (int $p): string => self::heading($p, $type, $monthName, $daysInMonth), $periods),
            'rows' => array_values($byLabel),
        ];
    }

    /** @param array<string,mixed> $row */
    public static function periodKey(array $row, string $type): int
    {
        return match ($type) {
            self::YEARLY => (int) $row['FiscalYear'],
            self::MONTHLY => (int) $row['CalendarYear'] * 100 + (int) $row['CalendarMonth'],
            default => (int) $row['WeekOfMonth'],
        };
    }

    public static function heading(int $period, string $type, string $monthName = '', int $daysInMonth = 31): string
    {
        if ($type === self::YEARLY) {
            return ($period - 1) . '/' . sprintf('%02d', $period - 2000);
        }
        if ($type === self::MONTHLY) {
            return self::monthAbbreviation($period % 100) . ' ' . intdiv($period, 100);
        }

        return $monthName . ' ' . match ($period) {
            1 => '1-7',
            2 => '8-14',
            3 => '15-21',
            4 => '22-28',
            default => "29-{$daysInMonth}",
        };
    }

    /** Label of the right-hand total column. */
    public static function totalHeading(string $type, DateTimeImmutable $start, DateTimeImmutable $end, DateTimeImmutable $now): string
    {
        if ($type === self::YEARLY) {
            return $end > $now ? 'TOTAL TO DATE' : 'ALL YEARS';
        }
        if ($type === self::MONTHLY) {
            $months = ((int) $end->format('Y') - (int) $start->format('Y')) * 12 + (int) $end->format('n') - (int) $start->format('n') + 1;
            if ($end->modify('+1 day') > $now) {
                return $months === 12 ? 'YTD TOTAL' : 'TOTAL TO DATE';
            }

            return $months === 12 ? 'YEARLY TOTAL' : 'PERIOD TOTAL';
        }

        return $now > $start->modify('first day of next month') ? 'MONTHLY TOTAL' : 'MTD TOTAL';
    }

    /**
     * Sorts body rows the way the old admin did: explicit sort order first, then biggest total first.
     *
     * @param list<array<string,mixed>> $rows rows carrying 'sortOrder' and 'total'
     * @return list<array<string,mixed>>
     */
    public static function sort(array $rows): array
    {
        usort($rows, static fn (array $a, array $b): int => [$a['sortOrder'], $b['total']] <=> [$b['sortOrder'], $a['total']]);

        return $rows;
    }

    /**
     * Column sums + grand total.
     *
     * @param list<array<string,mixed>> $rows
     * @return list<int>
     */
    public static function footer(array $rows, int $periodCount): array
    {
        $sums = array_fill(0, $periodCount + 1, 0);
        foreach ($rows as $row) {
            foreach ($row['values'] as $i => $value) {
                $sums[$i] += $value;
            }
            $sums[$periodCount] += $row['total'];
        }

        return $sums;
    }

    /**
     * The fixed week buckets the stats procedures write to: 1-7, 8-14, 15-21, 22-28 and 29-end.
     *
     * @return list<array{year:int, month:int, week:int, fiscalYear:int, start:string, end:string, endOfMonth:bool, endOfFiscalYear:bool}>
     */
    public static function weeklyPeriods(DateTimeImmutable $start, DateTimeImmutable $end): array
    {
        $periods = [];
        $month = $start->modify('first day of this month')->setTime(0, 0);
        while ($month->modify('last day of this month') <= $end) {
            $year = (int) $month->format('Y');
            $m = (int) $month->format('n');
            $days = (int) $month->format('t');
            foreach ([1 => [1, 7], 2 => [8, 14], 3 => [15, 21], 4 => [22, 28], 5 => [29, $days]] as $week => [$from, $to]) {
                if ($week === 5 && $days <= 28) {
                    continue;
                }
                $periods[] = [
                    'year' => $year,
                    'month' => $m,
                    'week' => $week,
                    'fiscalYear' => $m <= 3 ? $year : $year + 1,
                    'start' => sprintf('%04d-%02d-%02d', $year, $m, $from),
                    'end' => sprintf('%04d-%02d-%02d', $year, $m, $to),
                    'endOfMonth' => $week === 5 || ($week === 4 && $days === 28),
                    'endOfFiscalYear' => $week === 5 && $m === 3,
                ];
            }
            $month = $month->modify('first day of next month');
        }

        return $periods;
    }

    public static function monthAbbreviation(int $month): string
    {
        return ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'][max(1, min(12, $month)) - 1];
    }
}
