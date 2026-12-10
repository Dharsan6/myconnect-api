<?php

namespace App\Events;

use App\Events\Concerns\BroadcastsToEmployeeChannel;
use App\Models\Call;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Domain event emitted after an inbound call is routed to an employee.
 */
class InboundCallReceived implements ShouldBroadcast
{
    use BroadcastsToEmployeeChannel, Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public readonly Call $call,
    ) {}

    public function broadcastAs(): string
    {
        return 'inbound.alert';
    }

    public function broadcastOn(): array
    {
        return $this->employeePrivateChannels($this->call->employee_id);
    }

    public function broadcastWhen(): bool
    {
        return $this->isBroadcastingEnabled()
            && $this->isEmployeeActiveForBroadcast($this->call->employee_id);
    }

    /**
     * @return array{id: string}
     */
    public function broadcastWith(): array
    {
        return $this->idOnlyPayload($this->call->id);
    }
}
