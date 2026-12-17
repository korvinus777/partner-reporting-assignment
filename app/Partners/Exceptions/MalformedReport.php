<?php

namespace App\Partners\Exceptions;

/**
 * The file breaks the partner contract, so nothing from it may be imported.
 */
final class MalformedReport extends ImportRejected {}
