<?php

namespace App\Exceptions;

use RuntimeException;

class DispositionRequired extends RuntimeException
{
    public readonly string $pendingCallId;

    public function __construct(
        int|string $pendingCallId,
        string $message = 'Save the pending outcome first.',
    ) {
        parent::__construct($message);

        $this->pendingCallId = (string) $pendingCallId;
    }
}
