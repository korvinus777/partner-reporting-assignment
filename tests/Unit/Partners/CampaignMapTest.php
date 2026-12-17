<?php

namespace Tests\Unit\Partners;

use App\Partners\CampaignMap;
use App\Partners\ParsedReport;
use App\Partners\ReportRow;
use PHPUnit\Framework\TestCase;

class CampaignMapTest extends TestCase
{
    public function test_unassigned_codes_are_distinct_sorted_strings(): void
    {
        $row = static fn (string $day, string $code) => new ReportRow($day, $code, 1, 0, 100);
        $report = new ParsedReport([
            $row('2026-06-02', 'NB-X'),
            $row('2026-06-02', '123'),
            $row('2026-06-02', 'NB-A'),
            $row('2026-06-03', '123'),
        ]);

        $map = new CampaignMap(['NB-A' => 101]);

        $this->assertSame(['123', 'NB-X'], $map->unassignedCodes($report));
        $this->assertSame(101, $map->campaignFor('NB-A'));
        $this->assertNull($map->campaignFor('nb-a'), 'codes are matched exactly');
    }
}
