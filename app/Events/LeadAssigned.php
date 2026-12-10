<?php

namespace App\Events;

use App\Events\Concerns\BroadcastsToEmployeeChannel;
use App\Models\Lead;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Domain event emitted when a lead is assigned or reassigned to an employee.
 */
class LeadAssigned implements ShouldBroadcast
{
    use BroadcastsToEmployeeChannel, Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public readonly Lead $lead,
        public readonly int $assignedToUserId,
    ) {}

    public function broadcastAs(): string
    {
        return 'lead.assigned';
    }

    public function broadcastOn(): array
    {
        return $this->employeePrivateChannels($this->assignedToUserId);
    }

    public function broadcastWhen(): bool
    {
        return $this->isBroadcastingEnabled()
            && $this->lead->assigned_to === $this->assignedToUserId
            && $this->isEmployeeActiveForBroadcast($this->assignedToUserId);
    }

    /**
     * @return array{id: string}
     */
    public function broadcastWith(): array
    {
        return $this->idOnlyPayload($this->lead->id);
    }
}
