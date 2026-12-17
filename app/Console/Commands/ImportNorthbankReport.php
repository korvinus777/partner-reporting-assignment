<?php

namespace App\Console\Commands;

use App\Partners\DailyTotal;
use App\Partners\DeliveryImporter;
use App\Partners\Exceptions\ImportRejected;
use App\Partners\ImportResult;
use App\Partners\ImportStatus;
use App\Partners\Northbank\NorthbankReportParser;
use Illuminate\Console\Command;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Throwable;

class ImportNorthbankReport extends Command
{
    /** Value of partner_reports.partner and of ?partner= on the dashboard endpoint. */
    private const PARTNER = 'northbank-za';

    /**
     * The file was skipped, but other numbers are stored for its days. Only a person can
     * tell which ones are newer, so a batch load must not take this for success.
     */
    private const NEEDS_DECISION = 3;

    private const MAX_LISTED_CODES = 20;

    private const MAX_LISTED_DAYS = 10;

    protected $signature = 'partners:import-northbank
        {file : Path to one Northbank ZA Affiliate Report CSV}
        {--dry-run : Validate the file and show its daily totals without writing anything}
        {--force : Apply the file even if the same file was already imported}';

    protected $description = 'Import one Northbank ZA Affiliate Report delivery into Partners Summary';

    public function handle(DeliveryImporter $importer, NorthbankReportParser $parser): int
    {
        $startedAt = hrtime(true);
        $databaseMs = 0.0;

        if ($this->output->isVerbose()) {
            DB::listen(function (QueryExecuted $query) use (&$databaseMs) {
                $databaseMs += $query->time;
            });
        }

        $file = (string) $this->argument('file');

        try {
            $result = $importer->import(
                self::PARTNER,
                $parser,
                $file,
                dryRun: (bool) $this->option('dry-run'),
                force: (bool) $this->option('force'),
            );
        } catch (ImportRejected $e) {
            $this->error('Import failed. Nothing was changed.');
            foreach ($e->errors as $error) {
                $this->line('  - '.OutputFormatter::escape($error));
            }

            return self::FAILURE;
        } catch (Throwable $e) {
            // A database message can quote hundreds of rows, so it goes to the log only.
            report($e);
            $this->error('Import failed. Nothing was changed.');
            $this->line('  - unexpected '.class_basename($e).', details are in the application log');

            return self::FAILURE;
        }

        $this->printResult(OutputFormatter::escape(basename($file)), $result);

        if ($this->output->isVerbose()) {
            $this->line(sprintf(
                'Timing: %d ms total, %d ms in the database, peak memory %d MB',
                (hrtime(true) - $startedAt) / 1e6, $databaseMs, memory_get_peak_usage(true) / 1024 ** 2,
            ));
        }

        return $result->differingDays === [] ? self::SUCCESS : self::NEEDS_DECISION;
    }

    private function printResult(string $name, ImportResult $result): void
    {
        $days = count($result->report->dailyTotals);
        $rows = count($result->report->rows);

        match ($result->status) {
            ImportStatus::Imported => $this->info(
                "Imported {$name}: {$days} day(s) replaced, {$result->existingRows} row(s) removed, {$rows} row(s) written."
            ),
            ImportStatus::AlreadyImported => $this->warn(
                "Skipped {$name}: this file was already imported at {$result->previous->importedAt} (import #{$result->previous->id}). Nothing was changed."
            ),
            ImportStatus::DryRun => $this->info(
                "Dry run of {$name}: the file is valid. Nothing was written. It has {$days} day(s) and {$rows} row(s); "
                ."{$result->existingRows} row(s) are stored for these days now."
            ),
        };

        if ($result->differingDays !== []) {
            $hidden = count($result->differingDays) - self::MAX_LISTED_DAYS;
            $this->warn('Decision needed: the dashboard shows other numbers than this file for '
                .implode(', ', array_slice($result->differingDays, 0, self::MAX_LISTED_DAYS))
                .($hidden > 0 ? " and {$hidden} more day(s)" : '')
                .'. If the partner sent this file last, run again with --force; otherwise do nothing.');
        }

        if ($result->status === ImportStatus::DryRun && $result->previous !== null) {
            $this->warn("This file was already imported at {$result->previous->importedAt}; a real run would skip it.");
        }

        $this->line('File sha256: '.$result->sha256);
        $this->line('Daily totals in this file:');

        $this->table(
            ['Day', 'Rows', 'Registrations', 'First deposits', 'Commission (ZAR)'],
            array_map(fn (DailyTotal $total) => [
                $total->day,
                $total->rows,
                $total->registrations,
                $total->firstDeposits,
                self::formatMinor($total->commissionMinor),
            ], $result->report->dailyTotals),
        );

        // After a skip these codes may no longer be stored, so there is nothing to follow up.
        if ($result->unassignedCodes !== [] && $result->status !== ImportStatus::AlreadyImported) {
            // A dry run is how the codes are collected before a backfill, so it lists all of them.
            $limit = $result->status === ImportStatus::DryRun ? null : self::MAX_LISTED_CODES;
            $shown = array_slice($result->unassignedCodes, 0, $limit);
            $hidden = count($result->unassignedCodes) - count($shown);
            $this->warn('Tracking codes in this file without a campaign (imported as unassigned): '
                .OutputFormatter::escape(implode(', ', $shown))
                .($hidden > 0 ? " and {$hidden} more" : ''));
        }
    }

    private static function formatMinor(int $minor): string
    {
        return sprintf('%s%d.%02d', $minor < 0 ? '-' : '', intdiv(abs($minor), 100), abs($minor) % 100);
    }
}
