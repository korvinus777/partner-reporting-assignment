<?php

namespace App\Partners\Contracts;

use App\Partners\Exceptions\MalformedReport;
use App\Partners\ParsedReport;

/**
 * Turns one partner's file format into our report rows.
 *
 * This is the only part of an import that differs between partners. An
 * implementation is all-or-nothing and touches neither files nor the database.
 */
interface ReportParser
{
    /**
     * @param  string  $contents  the raw bytes of the delivered file
     *
     * @throws MalformedReport when any part of the file cannot be trusted
     */
    public function parse(string $contents): ParsedReport;
}
