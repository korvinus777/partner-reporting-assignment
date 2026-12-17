<?php

namespace App\Partners;

/**
 * An entry of the delivery log.
 */
final readonly class AppliedDelivery
{
    public function __construct(
        public int $id,
        public string $importedAt,
    ) {}
}
