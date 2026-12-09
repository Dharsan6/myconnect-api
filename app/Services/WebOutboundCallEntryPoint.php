<?php

namespace App\Services;

use App\Models\Call;
use App\Models\User;

/**
 * Internal web entry point delegating to the single StartOutboundCall service,
 * ensuring web and mobile clients share identical locking, blocking, and idempotency rules.
 */
class WebOutboundCallEntryPoint
{
    public function __construct(
        private readonly StartOutboundCall $startOutboundCall,
    ) {}

    /**
     * @return array{call: Call, created: bool}
     */
    public function startCall(
        User $employee,
        string $clientRequestId,
        ?int $leadId = null,
        ?int $followUpId = null,
        ?string $phone = null,
    ): array {
        return $this->startOutboundCall->execute(
            employee: $employee,
            clientRequestId: $clientRequestId,
            leadId: $leadId,
            followUpId: $followUpId,
            phone: $phone,
        );
    }
}
