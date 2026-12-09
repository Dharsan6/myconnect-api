<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Thrown when an outbound provider request fails with an unknown outcome (e.g. network timeout,
 * 5xx gateway error, or malformed response). Callers MUST preserve ambiguous state and never blind-retry.
 */
class PlivoAmbiguousFailureException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $errorCode = 'provider_ambiguous',
    ) {
        parent::__construct($message);
    }
}
