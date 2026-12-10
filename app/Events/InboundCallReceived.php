<?php

namespace App\Events;

use App\Models\Call;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Domain event emitted after an inbound call is routed to an employee.
 * B9 will trigger `inbound_call` push notifications and B10 will broadcast `inbound.alert`.
 */
class InboundCallReceived
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly Call $call,
    ) {}
}
