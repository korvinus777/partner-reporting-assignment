<?php

namespace App\Partners;

use App\Partners\Contracts\ReportParser;
use App\Partners\Exceptions\ImportAlreadyRunning;
use App\Partners\Exceptions\ImportRejected;
use App\Partners\Exceptions\UnreadableFile;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Applies one delivered file to Partners Summary.
 */
final class DeliveryImporter
{
    /**
     * Upper bound for a lock left behind by a killed process. Parsing happens
     * before the lock, so the lock only has to outlive the database write.
     */
    private const LOCK_SECONDS = 600;

    public function __construct(private readonly PartnerReportStore $store) {}

    /**
     * @throws ImportRejected when the delivery must not be applied; nothing is written in that case
     */
    public function import(
        string $partner,
        ReportParser $parser,
        string $path,
        bool $dryRun = false,
        bool $force = false,
    ): ImportResult {
        $campaigns = CampaignMap::fromConfig($partner);

        // Read once, so the logged hash always belongs to the rows that were stored.
        $contents = self::read($path);
        $sha256 = hash('sha256', $contents);
        $report = $parser->parse($contents);
        unset($contents);

        $result = fn (
            ImportStatus $status,
            ?AppliedDelivery $previous,
            int $existingRows,
            array $differingDays = [],
        ) => new ImportResult(
            $status, $sha256, $report, $campaigns->unassignedCodes($report), $existingRows, $previous, $differingDays,
        );

        if ($dryRun) {
            return $result(
                ImportStatus::DryRun,
                $this->store->findDelivery($partner, $sha256),
                $this->store->countRows($partner, $report->days()),
            );
        }

        $lock = Cache::lock("partner-import:{$partner}", self::LOCK_SECONDS);

        if (! $lock->get()) {
            throw new ImportAlreadyRunning([sprintf(
                'another import for %s is running; if it was interrupted, try again in %d minutes',
                $partner, self::LOCK_SECONDS / 60,
            )]);
        }

        try {
            $previous = $this->store->findDelivery($partner, $sha256);
            $existingRows = $this->store->countRows($partner, $report->days());

            // Applying an old file again would put superseded numbers back on the dashboard.
            if ($previous !== null && ! $force) {
                return $result(
                    ImportStatus::AlreadyImported,
                    $previous,
                    $existingRows,
                    $this->store->daysThatDiffer($partner, $report),
                );
            }

            $this->store->replaceDays($partner, $report, $campaigns, $sha256, basename($path));

            return $result(ImportStatus::Imported, $previous, $existingRows);
        } finally {
            self::release($lock);
        }
    }

    /**
     * The outcome is already decided here: a failed release must not turn a committed
     * import into a reported failure, or hide the real error. The lock then expires.
     */
    private static function release(Lock $lock): void
    {
        try {
            $lock->release();
        } catch (Throwable $e) {
            report($e);
        }
    }

    private static function read(string $path): string
    {
        $contents = is_file($path) && is_readable($path) ? file_get_contents($path) : false;

        if ($contents === false) {
            throw new UnreadableFile(["file not found or not readable: {$path}"]);
        }

        return $contents;
    }
}
