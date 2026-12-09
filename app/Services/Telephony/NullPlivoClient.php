<?php

namespace App\Services\Telephony;

use App\Contracts\PlivoClient;
use App\Models\Call;

/**
 * B5 no-op Plivo client. Live Plivo Voice API integration is deferred to B6.
 */
class NullPlivoClient implements PlivoClient
{
    public function initiateOutboundCall(Call $call, string $employeePhone, string $customerPhone): ?string
    {
        return null;
    }
}
