<?php

namespace App\Partners;

use App\Partners\Exceptions\PartnerNotConfigured;

/**
 * Maps a partner's tracking codes to our campaign ids.
 */
final readonly class CampaignMap
{
    /**
     * @param  array<array-key, int>  $campaigns  tracking code => campaign id
     */
    public function __construct(private array $campaigns) {}

    /**
     * @throws PartnerNotConfigured when the map is missing: falling back to an empty
     *                              one would silently turn every code into "unassigned"
     */
    public static function fromConfig(string $partner): self
    {
        $campaigns = config("partners.{$partner}.campaigns");

        if (! is_array($campaigns) || $campaigns === [] || array_filter($campaigns, is_int(...)) !== $campaigns) {
            throw new PartnerNotConfigured([
                "config/partners.php needs a 'campaigns' list (tracking code => campaign id) for {$partner}",
            ]);
        }

        return new self($campaigns);
    }

    /**
     * @return int|null null means the code is unassigned
     */
    public function campaignFor(string $code): ?int
    {
        return $this->campaigns[$code] ?? null;
    }

    /**
     * @return list<string> distinct codes of the report without a campaign, sorted
     */
    public function unassignedCodes(ParsedReport $report): array
    {
        $codes = [];

        foreach ($report->rows as $row) {
            if ($this->campaignFor($row->code) === null) {
                $codes[$row->code] = true;
            }
        }

        // PHP turns a numeric key such as "12345" into an int, so cast the codes back.
        $codes = array_map(strval(...), array_keys($codes));
        sort($codes, SORT_STRING);

        return $codes;
    }
}
