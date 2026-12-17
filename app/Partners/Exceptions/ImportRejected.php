<?php

namespace App\Partners\Exceptions;

use RuntimeException;

/**
 * An expected reason not to import a delivery. Always thrown before any write,
 * and its messages are meant for the operator.
 */
abstract class ImportRejected extends RuntimeException
{
    /**
     * @param  non-empty-list<string>  $errors
     */
    final public function __construct(public readonly array $errors)
    {
        parent::__construct(implode('; ', $errors));
    }
}
