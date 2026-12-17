<?php

namespace App\Partners;

use Illuminate\Support\Facades\DB;

/**
 * The only place that writes partner_reports and its delivery log.
 */
final class PartnerReportStore
{
    /** 100 rows of 7 columns stay below the lowest common bound parameter limit (999). */
    private const CHUNK = 100;

    public function findDelivery(string $partner, string $sha256): ?AppliedDelivery
    {
        $delivery = DB::table('partner_report_imports')
            ->where('partner', $partner)
            ->where('file_sha256', $sha256)
            ->orderByDesc('id')
            ->first();

        return $delivery === null ? null : new AppliedDelivery((int) $delivery->id, $delivery->imported_at);
    }

    /**
     * The days of the report for which the stored numbers are not those of the report.
     * Campaigns are ignored: they are our own assignment and may change after an import.
     *
     * @return list<string> in order
     */
    public function daysThatDiffer(string $partner, ParsedReport $report): array
    {
        // One small digest per day instead of a second copy of all rows. A code occurs once
        // per day, so XOR makes the digest independent of the row order.
        $add = static function (array &$digests, string $day, string $code, int ...$numbers): void {
            $row = hash('sha256', implode('|', $numbers).'|'.$code, true);
            $digests[$day] = isset($digests[$day]) ? $digests[$day] ^ $row : $row;
        };

        $expected = [];
        foreach ($report->rows as $row) {
            $add($expected, $row->day, $row->code, $row->registrations, $row->firstDeposits, $row->commissionMinor);
        }

        $stored = [];
        foreach (array_chunk($report->days(), self::CHUNK) as $chunk) {
            $rows = DB::table('partner_reports')
                ->select(['day', 'code', 'registrations', 'first_deposits', 'commission_minor'])
                ->where('partner', $partner)
                ->whereIn('day', $chunk)
                ->cursor();

            foreach ($rows as $row) {
                $add($stored, $row->day, $row->code, (int) $row->registrations, (int) $row->first_deposits, (int) $row->commission_minor);
            }
        }

        return array_values(array_filter(
            $report->days(),
            static fn (string $day) => ($stored[$day] ?? null) !== $expected[$day],
        ));
    }

    /**
     * @param  list<string>  $days
     */
    public function countRows(string $partner, array $days): int
    {
        $count = 0;

        foreach (array_chunk($days, self::CHUNK) as $chunk) {
            $count += DB::table('partner_reports')->where('partner', $partner)->whereIn('day', $chunk)->count();
        }

        return $count;
    }

    /**
     * Replaces every day of the report and logs the delivery, atomically: readers
     * see the old snapshot or the new one, and any error restores the old one.
     */
    public function replaceDays(
        string $partner,
        ParsedReport $report,
        CampaignMap $campaigns,
        string $sha256,
        string $fileName,
    ): void {
        $days = $report->days();

        DB::transaction(function () use ($partner, $report, $campaigns, $sha256, $fileName, $days) {
            // Delete and insert instead of upsert: a code that is missing from the
            // newer snapshot has to disappear.
            foreach (array_chunk($days, self::CHUNK) as $chunk) {
                DB::table('partner_reports')->where('partner', $partner)->whereIn('day', $chunk)->delete();
            }

            foreach (array_chunk($report->rows, self::CHUNK) as $chunk) {
                DB::table('partner_reports')->insert(array_map(static fn (ReportRow $row) => [
                    'partner' => $partner,
                    'day' => $row->day,
                    'code' => $row->code,
                    'campaign' => $campaigns->campaignFor($row->code),
                    'registrations' => $row->registrations,
                    'first_deposits' => $row->firstDeposits,
                    'commission_minor' => $row->commissionMinor,
                ], $chunk));
            }

            DB::table('partner_report_imports')->insert([
                'partner' => $partner,
                'file_sha256' => $sha256,
                'file_name' => $fileName,
                'first_day' => $days[0],
                'last_day' => $days[array_key_last($days)],
                'days_count' => count($days),
                'rows_count' => count($report->rows),
                'imported_at' => now(),
            ]);
        });
    }
}
