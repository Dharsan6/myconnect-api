<?php

namespace App\Events;

use App\Events\Concerns\BroadcastsToEmployeeChannel;
use App\Models\FollowUp;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Domain event emitted after a follow-up is created, completed, rescheduled, or reassigned.
 */
class FollowUpChanged implements ShouldBroadcast
{
    use BroadcastsToEmployeeChannel, Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public readonly FollowUp $followUp,
        public readonly string $action,
    ) {}

    public function broadcastAs(): string
    {
        return 'follow_up.changed';
    }

    public function broadcastOn(): array
    {
        if ($this->followUp->queue !== null) {
            return [];
        }

        return $this->employeePrivateChannels($this->followUp->assigned_to);
    }

    public function broadcastWhen(): bool
    {
        return $this->isBroadcastingEnabled()
            && $this->followUp->queue === null
            && $this->isEmployeeActiveForBroadcast($this->followUp->assigned_to);
    }

    /**
     * @return array{id: string}
     */
    public function broadcastWith(): array
    {
        return $this->idOnlyPayload($this->followUp->id);
    }
}
