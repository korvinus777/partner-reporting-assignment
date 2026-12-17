<?php

namespace App\Partners\Northbank;

use App\Partners\Contracts\ReportParser;
use App\Partners\Exceptions\MalformedReport;
use App\Partners\ParsedReport;
use App\Partners\ReportRow;
use Carbon\CarbonImmutable;

/**
 * Northbank ZA "Affiliate Report" CSV.
 *
 * Reads the whole file before giving up, so the operator gets every problem at
 * once and can send the list to the partner.
 */
final class NorthbankReportParser implements ReportParser
{
    /**
     * The currency is part of the last column name, so a feed in another
     * currency is rejected instead of being stored as ZAR.
     */
    private const HEADER = [
        'Report Date',
        'Tracking ID',
        'Sign Ups',
        'First Depositors',
        'Net Commission (ZAR)',
    ];

    /** The partner's reporting calendar decides which day is "today". */
    private const TIMEZONE = 'Africa/Johannesburg';

    /** Only there to catch a mistyped year, such as 0026. */
    private const FIRST_PLAUSIBLE_DAY = '2000-01-01';

    private const MAX_CODE_LENGTH = 255;

    private const MAX_REPORTED_ERRORS = 20;

    private const MAX_QUOTED_LENGTH = 50;

    private const UTF8_BOM = "\xEF\xBB\xBF";

    public function parse(string $contents): ParsedReport
    {
        if (str_starts_with($contents, self::UTF8_BOM)) {
            $contents = substr($contents, strlen(self::UTF8_BOM));
        }

        $records = self::records($contents);

        if (! $records->valid()) {
            throw new MalformedReport(['file is empty']);
        }

        self::assertHeader($records->current());
        $records->next();

        $rows = [];
        $errors = [];
        $firstSeen = [];
        $today = CarbonImmutable::now(self::TIMEZONE)->format('Y-m-d');

        for (; $records->valid(); $records->next()) {
            $line = $records->key();
            $record = $records->current();

            if ($record === ['']) {
                continue; // blank line, usually at the end of the export
            }

            $result = self::parseRecord($record, $today);

            if (! $result instanceof ReportRow) {
                foreach ($result as $error) {
                    $errors[] = "line {$line}: {$error}";
                }

                continue;
            }

            if (isset($firstSeen[$result->day][$result->code])) {
                $errors[] = "line {$line}: ".self::quote($result->code)." on {$record[0]} is already on line {$firstSeen[$result->day][$result->code]}";

                continue;
            }

            $firstSeen[$result->day][$result->code] = $line;
            $rows[] = $result;
        }

        // Quotes come in pairs in a valid CSV, but fgetcsv() accepts a file that ends inside one.
        // Any other broken quoting has usually been reported by line already.
        if ($errors === [] && substr_count($contents, '"') % 2 !== 0) {
            $errors[] = 'a quote is never closed, so the file may be cut off';
        }

        if ($errors !== []) {
            throw new MalformedReport(self::limit($errors));
        }

        if ($rows === []) {
            throw new MalformedReport(['file has a header but no data rows']);
        }

        return new ParsedReport($rows);
    }

    /**
     * DD/MM/YYYY to YYYY-MM-DD, as a plain calendar date.
     *
     * No date library on purpose: Carbon::parse() reads 02/06/2026 as 6 February,
     * createFromFormat() turns 31/02 into March, and a timezone could move the day.
     */
    public static function parseDay(string $value): ?string
    {
        if (preg_match('~^(\d{2})/(\d{2})/(\d{4})$~D', $value, $m) !== 1) {
            return null;
        }

        return checkdate((int) $m[2], (int) $m[1], (int) $m[3]) ? "{$m[3]}-{$m[2]}-{$m[1]}" : null;
    }

    public static function parseCount(string $value): ?int
    {
        // Nine digits always fit the signed 32-bit INTEGER column.
        return preg_match('/^\d{1,9}$/D', $value) === 1 ? (int) $value : null;
    }

    /**
     * "123.45" to 12345, "-0.75" to -75.
     *
     * Text arithmetic only: (int) (0.29 * 100) is 28. The sign comes from the
     * text because (int) "-0" is 0.
     */
    public static function parseMoneyToMinor(string $value): ?int
    {
        if (preg_match('/^(-?)(\d{1,15})\.(\d{2})$/D', $value, $m) !== 1) {
            return null;
        }

        $minor = (int) $m[2] * 100 + (int) $m[3];

        return $m[1] === '-' ? -$minor : $minor;
    }

    /**
     * @param  list<string>  $record
     * @param  string  $today  YYYY-MM-DD, the last day a report can contain
     * @return ReportRow|non-empty-list<string> the row, or everything that is wrong with it
     */
    private static function parseRecord(array $record, string $today): ReportRow|array
    {
        if (count($record) !== count(self::HEADER)) {
            return [sprintf('expected %d columns, got %d', count(self::HEADER), count($record))];
        }

        [$date, $code, $signUps, $depositors, $commission] = $record;

        $day = self::parseDay($date);
        $registrations = self::parseCount($signUps);
        $firstDeposits = self::parseCount($depositors);
        $commissionMinor = self::parseMoneyToMinor($commission);

        $errors = [];

        if ($day === null) {
            $errors[] = 'Report Date ['.self::quote($date).'] is not a valid DD/MM/YYYY date';
        } elseif ($day > $today) {
            $errors[] = "Report Date [{$date}] is in the future";
        } elseif ($day < self::FIRST_PLAUSIBLE_DAY) {
            $errors[] = "Report Date [{$date}] is too far in the past";
        }
        if ($code === '' || strlen($code) > self::MAX_CODE_LENGTH) {
            $errors[] = sprintf('Tracking ID is empty or longer than %d characters', self::MAX_CODE_LENGTH);
        } elseif (preg_match('/[",\x00-\x1F\x7F]/', $code) === 1) {
            // Stray quotes can merge several lines into one cell, which would lose their numbers.
            $errors[] = 'Tracking ID contains a quote, comma or line break, so the quoting of the file is broken';
        } elseif (preg_match('/(?! )[\p{Cc}\p{Cf}\p{Z}]/u', $code) !== 0) {
            // "NB-A" plus a no-break space looks like NB-A but would be unassigned. The match
            // is false, not 0, for invalid UTF-8. JSON escapes make the character visible.
            $errors[] = 'Tracking ID ['.self::quote(json_encode($code, JSON_INVALID_UTF8_SUBSTITUTE))
                .'] contains an invisible character or is not valid UTF-8';
        }
        if ($registrations === null) {
            $errors[] = 'Sign Ups ['.self::quote($signUps).'] is not a non-negative whole number';
        }
        if ($firstDeposits === null) {
            $errors[] = 'First Depositors ['.self::quote($depositors).'] is not a non-negative whole number';
        }
        if ($commissionMinor === null) {
            $errors[] = 'Net Commission (ZAR) ['.self::quote($commission).'] is not an amount with exactly two decimals';
        }

        return $errors === []
            ? new ReportRow($day, $code, $registrations, $firstDeposits, $commissionMinor)
            : $errors;
    }

    /**
     * @param  list<string>  $header
     */
    private static function assertHeader(array $header): void
    {
        if ($header !== self::HEADER) {
            throw new MalformedReport([sprintf(
                'line 1: unexpected header [%s], expected [%s]',
                self::quote(implode(',', $header), 200),
                implode(',', self::HEADER),
            )]);
        }
    }

    /**
     * Makes a value from the file safe to show. A missing closing quote can put the rest
     * of the file into one cell, and control characters could rewrite the terminal.
     */
    private static function quote(string $value, int $length = self::MAX_QUOTED_LENGTH): string
    {
        $value = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value);

        return mb_strlen($value) > $length ? mb_substr($value, 0, $length).'...' : $value;
    }

    /**
     * @return \Generator<int, list<string>> trimmed cells, keyed by the line the record starts on
     */
    private static function records(string $contents): \Generator
    {
        $stream = fopen('php://memory', 'r+b');
        fwrite($stream, $contents);
        rewind($stream);

        $line = 1;

        // The empty escape character is standard CSV and avoids a PHP 8.4 deprecation.
        while (($cells = fgetcsv($stream, null, ',', '"', '')) !== false) {
            yield $line => array_map(static fn (?string $cell) => trim((string) $cell), $cells);

            // A quoted cell may span lines; keep the reported numbers true to the file.
            $line += 1 + substr_count(implode('', $cells), "\n");
        }

        fclose($stream);
    }

    /**
     * @param  non-empty-list<string>  $errors
     * @return non-empty-list<string>
     */
    private static function limit(array $errors): array
    {
        $shown = array_slice($errors, 0, self::MAX_REPORTED_ERRORS);
        $hidden = count($errors) - count($shown);

        return $hidden > 0 ? [...$shown, "... and {$hidden} more"] : $shown;
    }
}
