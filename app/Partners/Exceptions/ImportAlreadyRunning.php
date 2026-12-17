<?php

namespace App\Partners\Exceptions;

/**
 * Another import for the same partner holds the lock.
 */
final class ImportAlreadyRunning extends ImportRejected {}
