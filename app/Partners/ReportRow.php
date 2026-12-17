<?php

namespace App\Partners;

/**
 * One validated line of a partner report: one tracking code on one day.
 */
final readonly class ReportRow
{
    /**
     * @param  string  $day  partner's calendar day, YYYY-MM-DD
     * @param  int  $commissionMinor  signed amount in minor units of the partner's currency
     */
    public function __construct(
        public string $day,
        public string $code,
        public int $registrations,
        public int $firstDeposits,
        public int $commissionMinor,
    ) {}
}
