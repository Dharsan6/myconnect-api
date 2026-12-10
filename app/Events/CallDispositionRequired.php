<?php

namespace App\Events;

use App\Events\Concerns\BroadcastsToEmployeeChannel;
use App\Models\Call;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Domain event emitted when a customer-answered call requires a mandatory disposition.
 */
class CallDispositionRequired implements ShouldBroadcast
{
    use BroadcastsToEmployeeChannel, Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public readonly Call $call,
    ) {}

    public function broadcastAs(): string
    {
        return 'call.disposition_required';
    }

    public function broadcastOn(): array
    {
        return $this->employeePrivateChannels($this->call->employee_id);
    }

    public function broadcastWhen(): bool
    {
        return $this->isBroadcastingEnabled()
            && $this->call->disposition_required
            && $this->call->disposition_saved_at === null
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
