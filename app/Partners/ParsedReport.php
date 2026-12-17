<?php

namespace App\Partners;

use InvalidArgumentException;

/**
 * A fully validated delivery: the complete snapshot of every day it contains.
 */
final readonly class ParsedReport
{
    /** @var non-empty-list<DailyTotal> ordered by day */
    public array $dailyTotals;

    /**
     * @param  non-empty-list<ReportRow>  $rows
     */
    public function __construct(public array $rows)
    {
        if ($rows === []) {
            throw new InvalidArgumentException('A report without rows does not describe any day.');
        }

        $this->dailyTotals = self::totalsByDay($rows);
    }

    /**
     * @return non-empty-list<string> every day the delivery replaces, in order
     */
    public function days(): array
    {
        return array_column($this->dailyTotals, 'day');
    }

    /**
     * @param  non-empty-list<ReportRow>  $rows
     * @return non-empty-list<DailyTotal>
     */
    private static function totalsByDay(array $rows): array
    {
        $sums = [];

        foreach ($rows as $row) {
            $sums[$row->day] ??= [0, 0, 0, 0];
            $sums[$row->day][0]++;
            $sums[$row->day][1] += $row->registrations;
            $sums[$row->day][2] += $row->firstDeposits;
            $sums[$row->day][3] += $row->commissionMinor;
        }

        ksort($sums);

        return array_map(
            static fn (string $day, array $sum) => new DailyTotal($day, ...$sum),
            array_keys($sums),
            $sums,
        );
    }
}
