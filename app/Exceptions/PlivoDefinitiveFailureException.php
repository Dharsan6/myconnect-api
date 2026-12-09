<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Thrown when Plivo definitively rejects an outbound call initiation (e.g. 4xx or invalid config)
 * and no provider call attempt was accepted. Safe to mark the reserved call as failed.
 */
class PlivoDefinitiveFailureException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $errorCode = 'provider_rejected',
    ) {
        parent::__construct($message);
    }
}
