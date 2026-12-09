<?php

namespace App\Contracts;

use App\Models\Call;

interface PlivoClient
{
    /**
     * Initiate an outbound call leg to the employee's registered phone.
     *
     * Returns the provider call UUID when an external call leg was created,
     * or null when live telephony is disabled (B5 local/stub mode).
     */
    public function initiateOutboundCall(Call $call, string $employeePhone, string $customerPhone): ?string;
}
