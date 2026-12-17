<?php

namespace App\Partners;

/**
 * What one day of a delivery adds up to: the numbers to compare with the portal.
 */
final readonly class DailyTotal
{
    public function __construct(
        public string $day,
        public int $rows,
        public int $registrations,
        public int $firstDeposits,
        public int $commissionMinor,
    ) {}
}
