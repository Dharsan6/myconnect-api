<?php

namespace App\Exceptions;

use RuntimeException;

class TransientPushException extends RuntimeException
{
    /**
     * @param  list<string>  $succeededTokens
     */
    public function __construct(
        string $message = '',
        public readonly array $succeededTokens = [],
        int $code = 0,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $code, $previous);
    }
}
