<?php

namespace Tests\Feature;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\PendingCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Everything is asserted through GET /reports/partners-summary, because that
 * is what the dashboard reads.
 */
class NorthbankImportTest extends TestCase
{
    use RefreshDatabase;

    private const HEADER = 'Report Date,Tracking ID,Sign Ups,First Depositors,Net Commission (ZAR)';

    /** 2 June as the dashboard must show it once both fixture deliveries are in. */
    private const CORRECTED_2_JUNE = [
        ['campaign' => null, 'registrations' => 2, 'first_deposits' => 0, 'commission_minor' => -75],
        ['campaign' => 101, 'registrations' => 11, 'first_deposits' => 2, 'commission_minor' => 12045],
        ['campaign' => 202, 'registrations' => 5, 'first_deposits' => 1, 'commission_minor' => 5000],
    ];

    private const UNTOUCHED_3_JUNE = [
        ['campaign' => 101, 'registrations' => 4, 'first_deposits' => 0, 'commission_minor' => 0],
    ];

    /** @var list<string> */
    private array $tempFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    public function test_initial_delivery_is_shown_per_campaign_with_unknown_codes_unassigned(): void
    {
        $this->import('initial.csv')->assertSuccessful();

        $this->assertDashboard('2026-06-02', [
            ['campaign' => null, 'registrations' => 3, 'first_deposits' => 1, 'commission_minor' => 2000],
            ['campaign' => 101, 'registrations' => 10, 'first_deposits' => 2, 'commission_minor' => 12345],
            ['campaign' => 202, 'registrations' => 5, 'first_deposits' => 1, 'commission_minor' => 5000],
        ]);
        $this->assertDashboard('2026-06-03', self::UNTOUCHED_3_JUNE);
    }

    public function test_correction_replaces_the_days_in_the_file_and_leaves_other_days_alone(): void
    {
        $this->import('initial.csv')->assertSuccessful();
        $this->import('replacement.csv')->assertSuccessful();

        // NB-OLD is gone, NB-X appears as unassigned, NB-A carries the corrected figures.
        $this->assertDashboard('2026-06-02', self::CORRECTED_2_JUNE);
        // 3 June is not in replacement.csv, so it keeps the initial delivery.
        $this->assertDashboard('2026-06-03', self::UNTOUCHED_3_JUNE);

        $this->assertDatabaseMissing('partner_reports', ['partner' => 'northbank-za', 'code' => 'NB-OLD']);
        $this->assertDatabaseHas('partner_reports', ['partner' => 'northbank-za', 'code' => 'NB-X', 'campaign' => null]);
    }

    public function test_dashboard_daily_totals_match_the_partner_portal_after_both_deliveries(): void
    {
        $this->import('initial.csv')->assertSuccessful();
        $this->import('replacement.csv')->assertSuccessful();

        $portal = array_map(
            fn (string $line) => str_getcsv($line, ',', '"', ''),
            file(base_path('fixtures/portal.csv'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES),
        );
        $this->assertSame(['day', 'registrations', 'first_deposits', 'commission_zar'], array_shift($portal));
        $this->assertCount(2, $portal);

        foreach ($portal as [$day, $registrations, $firstDeposits, $commissionZar]) {
            $rows = collect($this->dashboard($day));

            $this->assertSame((int) $registrations, $rows->sum('registrations'), "registrations on {$day}");
            $this->assertSame((int) $firstDeposits, $rows->sum('first_deposits'), "first deposits on {$day}");
            // Compare as decimal text so the check itself has no float rounding.
            $this->assertSame($commissionZar, self::minorToDecimal($rows->sum('commission_minor')), "commission on {$day}");
        }
    }

    public function test_replaying_the_latest_delivery_changes_nothing(): void
    {
        $this->import('initial.csv')->assertSuccessful();
        $this->import('replacement.csv')->assertSuccessful();
        $rowsBefore = DB::table('partner_reports')->orderBy('id')->get()->toArray();

        $this->import('replacement.csv')->assertSuccessful();

        $this->assertEquals($rowsBefore, DB::table('partner_reports')->orderBy('id')->get()->toArray());
        $this->assertDashboard('2026-06-02', self::CORRECTED_2_JUNE);
        $this->assertDashboard('2026-06-03', self::UNTOUCHED_3_JUNE);
        $this->assertDatabaseCount('partner_report_imports', 2);
    }

    public function test_replaying_a_superseded_delivery_does_not_bring_back_old_numbers(): void
    {
        $this->import('initial.csv')->assertSuccessful();
        $this->import('replacement.csv')->assertSuccessful();

        $this->import('initial.csv')
            ->expectsOutputToContain('already imported')
            ->doesntExpectOutputToContain('NB-OLD')
            ->assertExitCode(3);

        $this->assertDashboard('2026-06-02', self::CORRECTED_2_JUNE);
        $this->assertDashboard('2026-06-03', self::UNTOUCHED_3_JUNE);
    }

    public function test_skip_asks_for_a_decision_when_other_numbers_are_stored_for_the_file(): void
    {
        // Loaded in the wrong order: the correction first, the superseded file second.
        $this->import('replacement.csv')->assertSuccessful();
        $this->import('initial.csv')->assertSuccessful();

        $this->import('replacement.csv')
            ->expectsOutputToContain('shows other numbers than this file for 2026-06-02.')
            ->assertExitCode(3);

        $this->import('replacement.csv', ['--force' => true])->assertSuccessful();
        $this->assertDashboard('2026-06-02', self::CORRECTED_2_JUNE);
        $this->assertDashboard('2026-06-03', self::UNTOUCHED_3_JUNE);

        // Its numbers are on the dashboard again, so there is nothing to decide.
        $this->import('replacement.csv')
            ->doesntExpectOutputToContain('Decision needed')
            ->assertSuccessful();
    }

    public function test_skip_needs_no_decision_while_the_numbers_of_the_file_are_still_stored(): void
    {
        $file = $this->report('10/06/2026,NB-A,1,0,1.00', '20/06/2026,NB-X,2,1,-2.00', '20/06/2026,NB-A,3,0,3.00');
        $this->importFile($file)->assertSuccessful();

        // Later deliveries before, between and after its days, but not for them.
        $this->importFile($this->report('09/06/2026,NB-A,9,0,9.00'))->assertSuccessful();
        $this->importFile($this->report('15/06/2026,NB-A,9,0,9.00'))->assertSuccessful();
        $this->importFile($this->report('21/06/2026,NB-A,9,0,9.00'))->assertSuccessful();
        // The same day of another partner, and a campaign assigned afterwards.
        DB::table('partner_reports')->insert([
            'partner' => 'legacy', 'day' => '2026-06-20', 'code' => 'NB-A', 'campaign' => 7,
            'registrations' => 99, 'first_deposits' => 9, 'commission_minor' => 9900,
        ]);
        DB::table('partner_reports')->where('code', 'NB-X')->update(['campaign' => 303]);

        $this->importFile($file)
            ->expectsOutputToContain('already imported')
            ->doesntExpectOutputToContain('Decision needed')
            ->assertSuccessful();

        // The same numbers delivered again in another row order do not need a decision either.
        $this->importFile($this->report('20/06/2026,NB-A,3,0,3.00', '20/06/2026,NB-X,2,1,-2.00'))->assertSuccessful();
        $this->importFile($file)->assertSuccessful();
    }

    #[DataProvider('laterCorrections')]
    public function test_skip_needs_a_decision_after_any_change_to_a_day_of_the_file(string ...$correction): void
    {
        $file = $this->report('10/06/2026,NB-A,1,0,1.00', '20/06/2026,NB-A,3,2,3.00', '20/06/2026,NB-B,2,1,2.00');
        $this->importFile($file)->assertSuccessful();
        $this->importFile($this->report(...$correction))->assertSuccessful();

        $this->importFile($file)
            ->expectsOutputToContain('shows other numbers than this file for 2026-06-20.')
            ->assertExitCode(3);
    }

    public static function laterCorrections(): array
    {
        return [
            'registrations' => ['20/06/2026,NB-A,4,2,3.00', '20/06/2026,NB-B,2,1,2.00'],
            'first deposits' => ['20/06/2026,NB-A,3,1,3.00', '20/06/2026,NB-B,2,1,2.00'],
            'commission' => ['20/06/2026,NB-A,3,2,-3.00', '20/06/2026,NB-B,2,1,2.00'],
            'code removed' => ['20/06/2026,NB-A,3,2,3.00'],
            'code added' => ['20/06/2026,NB-A,3,2,3.00', '20/06/2026,NB-B,2,1,2.00', '20/06/2026,NB-C,0,0,0.00'],
            'same daily total, codes swapped' => ['20/06/2026,NB-B,3,2,3.00', '20/06/2026,NB-A,2,1,2.00'],
        ];
    }

    public function test_dry_run_lists_every_unassigned_code(): void
    {
        $contents = self::HEADER."\n";
        foreach (range(10, 40) as $n) {
            $contents .= "02/06/2026,NB-{$n},1,0,1.00\n";
        }
        $file = $this->tempFile($contents);

        $this->artisan('partners:import-northbank', ['file' => $file, '--dry-run' => true])
            ->expectsOutputToContain('NB-39, NB-40')
            ->assertSuccessful();
        $this->artisan('partners:import-northbank', ['file' => $file])
            ->expectsOutputToContain('NB-29 and 11 more')
            ->assertSuccessful();
    }

    public function test_failed_lock_release_does_not_report_a_committed_import_as_failed(): void
    {
        $lock = \Mockery::mock(Lock::class);
        $lock->shouldReceive('get')->once()->andReturnTrue();
        $lock->shouldReceive('release')->once()->andThrow(new \RuntimeException('cache is gone'));
        Cache::shouldReceive('lock')->once()->andReturn($lock);

        $this->import('initial.csv')
            ->expectsOutputToContain('Imported initial.csv')
            ->assertSuccessful();

        $this->assertDashboard('2026-06-03', self::UNTOUCHED_3_JUNE);
    }

    public function test_force_reapplies_a_delivery_when_the_operator_asks_for_it(): void
    {
        $this->import('initial.csv')->assertSuccessful();
        $this->import('replacement.csv')->assertSuccessful();

        $this->import('initial.csv', ['--force' => true])->assertSuccessful();

        $this->assertDatabaseHas('partner_reports', ['partner' => 'northbank-za', 'day' => '2026-06-02', 'code' => 'NB-OLD']);
        $this->assertSame(1, collect($this->dashboard('2026-06-02'))->firstWhere('campaign', null)['first_deposits']);
        $this->assertDatabaseCount('partner_reports', 4);
        $this->assertDatabaseCount('partner_report_imports', 3);
    }

    public function test_dry_run_validates_without_writing(): void
    {
        $this->import('initial.csv', ['--dry-run' => true])
            ->expectsOutputToContain('Nothing was written')
            ->assertSuccessful();

        $this->assertDatabaseCount('partner_reports', 0);
        $this->assertDatabaseCount('partner_report_imports', 0);
        $this->assertDashboard('2026-06-02', []);
    }

    public function test_dry_run_shows_what_is_already_stored_for_the_days_in_the_file(): void
    {
        $this->import('initial.csv')->assertSuccessful();

        $this->import('replacement.csv', ['--dry-run' => true])
            ->expectsOutputToContain('3 row(s) are stored for these days now')
            ->assertSuccessful();

        $this->assertDatabaseHas('partner_reports', ['code' => 'NB-OLD']);
        $this->assertDatabaseCount('partner_report_imports', 1);
    }

    #[DataProvider('malformedFiles')]
    public function test_malformed_file_fails_and_leaves_the_previous_report_intact(string $contents): void
    {
        $this->import('initial.csv')->assertSuccessful();
        $this->import('replacement.csv')->assertSuccessful();
        $rowsBefore = DB::table('partner_reports')->orderBy('id')->get()->toArray();

        $this->artisan('partners:import-northbank', ['file' => $this->tempFile($contents)])
            ->expectsOutputToContain('Nothing was changed')
            ->assertFailed();

        $this->assertEquals($rowsBefore, DB::table('partner_reports')->orderBy('id')->get()->toArray());
        $this->assertDashboard('2026-06-02', self::CORRECTED_2_JUNE);
        $this->assertDashboard('2026-06-03', self::UNTOUCHED_3_JUNE);
        $this->assertDatabaseCount('partner_report_imports', 2);
    }

    /**
     * Apart from the two files without data rows, every case starts with a valid
     * row for 2 June, so a partial import would be visible on the dashboard.
     */
    public static function malformedFiles(): array
    {
        $h = self::HEADER."\n";
        $valid = "02/06/2026,NB-A,99,9,999.99\n";

        return [
            'empty file' => [''],
            'header only' => [$h],
            'no header' => [$valid],
            'renamed column' => ["Report Date,Tracking ID,Sign Ups,First Depositors,Commission\n".$valid],
            'other currency in header' => ["Report Date,Tracking ID,Sign Ups,First Depositors,Net Commission (USD)\n".$valid],
            'missing column' => [$h.$valid."02/06/2026,NB-B,5,1\n"],
            'extra column' => [$h.$valid."02/06/2026,NB-B,5,1,50.00,oops\n"],
            'iso date' => [$h.$valid."2026-06-03,NB-A,4,0,0.00\n"],
            'us date order' => [$h.$valid."06/13/2026,NB-A,4,0,0.00\n"],
            'impossible date' => [$h.$valid."31/02/2026,NB-A,4,0,0.00\n"],
            'short date' => [$h.$valid."3/6/2026,NB-A,4,0,0.00\n"],
            'future date' => [$h.$valid."02/06/2999,NB-A,4,0,0.00\n"],
            'mistyped year' => [$h.$valid."02/06/0026,NB-B,4,0,0.00\n"],
            'no-break space in tracking id' => [$h.$valid."02/06/2026,NB-A\u{A0},5,1,50.00\n"],
            'file ends inside a quote' => [$h.$valid.'02/06/2026,NB-B,5,1,"50.00'],
            'empty tracking id' => [$h.$valid."02/06/2026,,5,1,50.00\n"],
            'stray quotes merging two rows' => [$h.$valid."02/06/2026,\"NB-B,5,1,50.00\n02/06/2026,NB-C\",3,1,20.00\n"],
            'negative count' => [$h.$valid."02/06/2026,NB-B,-5,1,50.00\n"],
            'fractional count' => [$h.$valid."02/06/2026,NB-B,5.5,1,50.00\n"],
            'text count' => [$h.$valid."02/06/2026,NB-B,five,1,50.00\n"],
            'one decimal' => [$h.$valid."02/06/2026,NB-B,5,1,50.0\n"],
            'three decimals' => [$h.$valid."02/06/2026,NB-B,5,1,50.000\n"],
            'no decimals' => [$h.$valid."02/06/2026,NB-B,5,1,50\n"],
            'thousands separator' => [$h.$valid."02/06/2026,NB-B,5,1,\"1,050.00\"\n"],
            'decimal comma' => [$h.$valid."02/06/2026,NB-B,5,1,\"50,00\"\n"],
            'currency symbol' => [$h.$valid."02/06/2026,NB-B,5,1,R50.00\n"],
            'empty commission' => [$h.$valid."02/06/2026,NB-B,5,1,\n"],
            'duplicate day and code' => [$h.$valid."02/06/2026,NB-A,1,0,1.00\n"],
            'bad last line after valid rows' => [$h.$valid."02/06/2026,NB-B,5,1,50.00\n03/06/2026,NB-A,4,0,oops\n"],
        ];
    }

    public function test_database_failure_in_the_middle_of_an_import_rolls_everything_back(): void
    {
        $this->import('initial.csv')->assertSuccessful();
        $rowsBefore = DB::table('partner_reports')->orderBy('id')->get()->toArray();

        // Let the delete and the inserts into partner_reports succeed, then break the last write.
        DB::beforeExecuting(function (string $query) {
            if (str_starts_with($query, 'insert into "partner_report_imports"')) {
                throw new \RuntimeException('simulated database failure');
            }
        });

        $this->import('replacement.csv')
            ->expectsOutputToContain('Nothing was changed')
            ->doesntExpectOutputToContain('simulated database failure')
            ->assertFailed();

        $this->assertEquals($rowsBefore, DB::table('partner_reports')->orderBy('id')->get()->toArray());
        $this->assertSame(1, collect($this->dashboard('2026-06-02'))->firstWhere('campaign', null)['first_deposits']);
        $this->assertDatabaseCount('partner_report_imports', 1);
        $this->assertTrue(Cache::lock('partner-import:northbank-za', 1)->get(), 'the lock is released after a failure');
    }

    public function test_second_import_is_refused_while_one_is_running(): void
    {
        $this->import('initial.csv')->assertSuccessful();
        $running = Cache::lock('partner-import:northbank-za', 60);
        $this->assertTrue($running->get());

        $this->import('replacement.csv')
            ->expectsOutputToContain('another import for northbank-za is running')
            ->assertFailed();

        $this->assertDatabaseHas('partner_reports', ['code' => 'NB-OLD']);
        $this->assertDatabaseCount('partner_report_imports', 1);

        // The refused run must not have released the lock it does not own.
        $this->assertFalse(Cache::lock('partner-import:northbank-za', 60)->get());

        $running->release();
        $this->import('replacement.csv')->assertSuccessful();
        $this->assertDashboard('2026-06-02', self::CORRECTED_2_JUNE);
    }

    public function test_missing_campaign_map_fails_instead_of_unassigning_every_code(): void
    {
        config(['partners.northbank-za' => null]);

        $this->import('initial.csv')
            ->expectsOutputToContain('config/partners.php needs')
            ->assertFailed();

        $this->assertDatabaseCount('partner_reports', 0);
    }

    public function test_numeric_tracking_codes_are_kept_as_delivered(): void
    {
        $contents = self::HEADER."\n02/06/2026,00123,1,0,1.00\n02/06/2026,123,2,0,2.00\n";

        $this->artisan('partners:import-northbank', ['file' => $this->tempFile($contents)])
            ->expectsOutputToContain('00123, 123')
            ->assertSuccessful();

        $this->assertSame(['00123', '123'], DB::table('partner_reports')->orderBy('code')->pluck('code')->all());
    }

    public function test_console_markup_in_the_file_is_printed_as_text(): void
    {
        $contents = self::HEADER."\n02/06/2026,<fg=zzz>,1,0,1.00\n02/06/2026,<info>,2,0,2.00\n";

        $this->artisan('partners:import-northbank', ['file' => $this->tempFile($contents)])
            ->expectsOutputToContain('<fg=zzz>, <info>')
            ->assertSuccessful();
        $this->assertDatabaseCount('partner_reports', 2);

        $this->artisan('partners:import-northbank', ['file' => $this->tempFile($contents."02/06/2026,NB-A,<fg=zzz>,0,1.00\n")])
            ->expectsOutputToContain('Sign Ups [<fg=zzz>]')
            ->assertFailed();
    }

    public function test_missing_file_fails(): void
    {
        $this->artisan('partners:import-northbank', ['file' => base_path('fixtures/does-not-exist.csv')])
            ->assertFailed();

        $this->assertDatabaseCount('partner_reports', 0);
    }

    public function test_tolerated_formatting_bom_crlf_padding_and_trailing_blank_line(): void
    {
        $contents = "\xEF\xBB\xBF".self::HEADER."\r\n02/06/2026,NB-A,11,2,120.45\r\n02/06/2026, NB-X ,2,0,-0.75\r\n\r\n";

        $this->artisan('partners:import-northbank', ['file' => $this->tempFile($contents)])->assertSuccessful();

        $this->assertDashboard('2026-06-02', [
            ['campaign' => null, 'registrations' => 2, 'first_deposits' => 0, 'commission_minor' => -75],
            ['campaign' => 101, 'registrations' => 11, 'first_deposits' => 2, 'commission_minor' => 12045],
        ]);
        $this->assertDatabaseHas('partner_reports', ['code' => 'NB-X']);
    }

    public function test_northbank_imports_do_not_touch_other_partners(): void
    {
        DB::table('partner_reports')->insert([
            'partner' => 'legacy', 'day' => '2026-06-02', 'code' => 'OLD',
            'campaign' => 7, 'registrations' => 4, 'first_deposits' => 1,
            'commission_minor' => 1250,
        ]);

        $this->import('initial.csv')->assertSuccessful();
        $this->import('replacement.csv')->assertSuccessful();

        $this->getJson('/reports/partners-summary?partner=legacy&day=2026-06-02')
            ->assertOk()
            ->assertExactJson(['data' => [[
                'campaign' => 7, 'registrations' => 4, 'first_deposits' => 1,
                'commission_minor' => 1250,
            ]]]);
    }

    private function import(string $fixture, array $options = []): PendingCommand
    {
        return $this->artisan('partners:import-northbank', ['file' => base_path('fixtures/'.$fixture)] + $options);
    }

    private function report(string ...$rows): string
    {
        return $this->tempFile(self::HEADER."\n".implode("\n", $rows)."\n");
    }

    private function importFile(string $path): PendingCommand
    {
        return $this->artisan('partners:import-northbank', ['file' => $path]);
    }

    private function dashboard(string $day): array
    {
        return $this->getJson('/reports/partners-summary?partner=northbank-za&day='.$day)
            ->assertOk()
            ->json('data');
    }

    private function assertDashboard(string $day, array $expected): void
    {
        $this->getJson('/reports/partners-summary?partner=northbank-za&day='.$day)
            ->assertOk()
            ->assertExactJson(['data' => $expected]);
    }

    private function tempFile(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'northbank-');
        file_put_contents($path, $contents);

        return $this->tempFiles[] = $path;
    }

    private static function minorToDecimal(int $minor): string
    {
        return sprintf('%s%d.%02d', $minor < 0 ? '-' : '', intdiv(abs($minor), 100), abs($minor) % 100);
    }
}
