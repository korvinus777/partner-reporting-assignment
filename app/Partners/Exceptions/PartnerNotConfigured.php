<?php

namespace App\Partners\Exceptions;

/**
 * config/partners.php has no usable campaign map for the partner.
 */
final class PartnerNotConfigured extends ImportRejected {}
