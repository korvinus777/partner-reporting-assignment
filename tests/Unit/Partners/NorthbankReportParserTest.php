<?php

namespace Tests\Unit\Partners;

use App\Partners\DailyTotal;
use App\Partners\Exceptions\MalformedReport;
use App\Partners\Northbank\NorthbankReportParser;
use App\Partners\ParsedReport;
use App\Partners\ReportRow;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class NorthbankReportParserTest extends TestCase
{
    private const HEADER = 'Report Date,Tracking ID,Sign Ups,First Depositors,Net Commission (ZAR)';

    public function test_valid_file_becomes_typed_rows_and_totals_ordered_by_day(): void
    {
        $report = (new NorthbankReportParser)->parse(
            self::HEADER."\n03/06/2026,NB-A,4,0,0.00\n02/06/2026,NB-A,11,2,120.45\n02/06/2026,NB-X,2,0,-0.75\n"
        );

        $this->assertEquals(new ReportRow('2026-06-02', 'NB-X', 2, 0, -75), $report->rows[2]);
        $this->assertSame(['2026-06-02', '2026-06-03'], $report->days());
        $this->assertEquals(new DailyTotal('2026-06-02', 2, 13, 2, 11970), $report->dailyTotals[0]);
    }

    public function test_every_problem_is_reported_with_its_line_number(): void
    {
        $contents = self::HEADER."\n"
            ."02/06/2026,NB-A,1,0,1.00\n"
            ."\n"
            ."31/02/2026,NB-B,-1,0,1.0\n"
            ."02/06/2026,\"NB\nC\",1,0,1.00\n"   // one record on lines 5 and 6
            ."02/06/2026,NB-A,1,0,1.00\n";

        try {
            (new NorthbankReportParser)->parse($contents);
            $this->fail('The file must be rejected.');
        } catch (MalformedReport $e) {
            $this->assertSame([
                'line 4: Report Date [31/02/2026] is not a valid DD/MM/YYYY date',
                'line 4: Sign Ups [-1] is not a non-negative whole number',
                'line 4: Net Commission (ZAR) [1.0] is not an amount with exactly two decimals',
                'line 5: Tracking ID contains a quote, comma or line break, so the quoting of the file is broken',
                'line 7: NB-A on 02/06/2026 is already on line 2',
            ], $e->errors);
        }
    }

    public function test_a_broken_cell_is_shortened_and_cleaned_in_the_message(): void
    {
        // The quote is never closed, so the rest of the file ends up in one cell.
        $contents = self::HEADER."\n02/06/2026,NB-A,1,0,\"\x1B[2J50.00\n".str_repeat("02/06/2026,NB-B,1,0,1.00\n", 1000);

        try {
            (new NorthbankReportParser)->parse($contents);
            $this->fail('The file must be rejected.');
        } catch (MalformedReport $e) {
            $this->assertCount(1, $e->errors);
            $this->assertStringStartsWith('line 2: Net Commission (ZAR) [ [2J50.00 02/06/2026,NB-B', $e->errors[0]);
            $this->assertLessThan(160, strlen($e->errors[0]));
            $this->assertDoesNotMatchRegularExpression('/[\x00-\x1F]/', $e->errors[0]);
        }
    }

    public function test_the_last_accepted_day_is_today_in_the_partners_calendar(): void
    {
        // 23:30 on 2 June in UTC is already 3 June in South Africa.
        CarbonImmutable::setTestNow('2026-06-02 23:30:00 UTC');

        try {
            $this->assertSame(['2026-06-03'], $this->parseRow('03/06/2026,NB-A,1,0,1.00')->days());
            $this->assertRejected('line 2: Report Date [04/06/2026] is in the future', '04/06/2026,NB-A,1,0,1.00');
            $this->assertRejected('line 2: Report Date [02/06/0026] is too far in the past', '02/06/0026,NB-A,1,0,1.00');
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_invisible_characters_in_a_tracking_code_are_rejected_and_shown(): void
    {
        $problem = 'contains an invisible character or is not valid UTF-8';

        $this->assertRejected('line 2: Tracking ID ["NB-A\u00a0"] '.$problem, "02/06/2026,NB-A\u{A0},1,0,1.00");
        $this->assertRejected('line 2: Tracking ID ["NB\u200b-A"] '.$problem, "02/06/2026,NB\u{200B}-A,1,0,1.00");
        $this->assertRejected('line 2: Tracking ID ["NB-\ufffd"] '.$problem, "02/06/2026,NB-\xE9,1,0,1.00");

        $this->assertSame('NB É 1', $this->parseRow('02/06/2026,NB É 1,1,0,1.00')->rows[0]->code);
    }

    public function test_a_file_that_ends_inside_a_quote_is_rejected(): void
    {
        $this->assertRejected('a quote is never closed, so the file may be cut off', '02/06/2026,NB-A,1,0,"1.00');

        $this->assertSame(100, $this->parseRow('02/06/2026,"NB-A",1,0,"1.00"')->rows[0]->commissionMinor);
    }

    private function parseRow(string $row): ParsedReport
    {
        return (new NorthbankReportParser)->parse(self::HEADER."\n".$row);
    }

    private function assertRejected(string $error, string $row): void
    {
        try {
            $this->parseRow($row);
        } catch (MalformedReport $e) {
            $this->assertSame([$error], $e->errors);

            return;
        }

        $this->fail('The file must be rejected.');
    }

    public function test_a_long_list_of_problems_is_cut(): void
    {
        try {
            (new NorthbankReportParser)->parse(self::HEADER."\n".str_repeat("oops\n", 25));
            $this->fail('The file must be rejected.');
        } catch (MalformedReport $e) {
            $this->assertCount(21, $e->errors);
            $this->assertSame('... and 5 more', $e->errors[20]);
        }
    }

    #[DataProvider('money')]
    public function test_commission_is_converted_to_minor_units_without_floats(string $input, ?int $expected): void
    {
        $this->assertSame($expected, NorthbankReportParser::parseMoneyToMinor($input));
    }

    public static function money(): array
    {
        return [
            ['123.45', 12345],
            ['120.45', 12045],
            ['169.70', 16970],   // (int) (169.70 * 100) is 16969
            ['0.29', 29],        // (int) (0.29 * 100) is 28
            ['1.15', 115],       // (int) (1.15 * 100) is 114
            ['0.00', 0],
            ['-0.75', -75],      // the sign lives on a "-0" integer part
            ['-0.00', 0],
            ['-1234567.89', -123456789],
            ['50', null],
            ['50.0', null],
            ['50.000', null],
            ['1,050.00', null],
            ['50,00', null],
            ['+50.00', null],
            ['R50.00', null],
            ['.50', null],
            ['', null],
            ['1e3', null],
            ["50.00\n", null],
        ];
    }

    #[DataProvider('days')]
    public function test_report_date_is_read_as_day_month_year(string $input, ?string $expected): void
    {
        $this->assertSame($expected, NorthbankReportParser::parseDay($input));
    }

    public static function days(): array
    {
        return [
            ['02/06/2026', '2026-06-02'],  // 2 June, not 6 February
            ['03/06/2026', '2026-06-03'],
            ['31/12/2025', '2025-12-31'],
            ['29/02/2024', '2024-02-29'],
            ['29/02/2026', null],          // not a leap year
            ['31/02/2026', null],
            ['06/13/2026', null],          // US order
            ['2026-06-02', null],
            ['2/6/2026', null],
            ['02/06/26', null],
            ['02-06-2026', null],
            ["02/06/2026\n", null],
            ['', null],
        ];
    }

    #[DataProvider('counts')]
    public function test_counts_are_non_negative_whole_numbers(string $input, ?int $expected): void
    {
        $this->assertSame($expected, NorthbankReportParser::parseCount($input));
    }

    public static function counts(): array
    {
        return [
            ['0', 0],
            ['18', 18],
            ['007', 7],
            ['-1', null],
            ['1.0', null],
            ['1e3', null],
            ['', null],
            ['12345678901', null],
            ["18\n", null],
        ];
    }
}
