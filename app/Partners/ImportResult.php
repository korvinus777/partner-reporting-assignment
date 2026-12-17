<?php

namespace App\Partners;

final readonly class ImportResult
{
    /**
     * @param  list<string>  $unassignedCodes
     * @param  int  $existingRows  rows stored for the file's days before this run
     * @param  AppliedDelivery|null  $previous  the last time this exact file was applied
     * @param  list<string>  $differingDays  for a skipped file: its days for which other numbers are stored now
     */
    public function __construct(
        public ImportStatus $status,
        public string $sha256,
        public ParsedReport $report,
        public array $unassignedCodes,
        public int $existingRows,
        public ?AppliedDelivery $previous,
        public array $differingDays = [],
    ) {}
}
