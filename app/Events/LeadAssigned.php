<?php

namespace App\Events;

use App\Models\Lead;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Domain event emitted when a lead is assigned or reassigned to an employee.
 * B9 triggers `lead_assigned` push notifications; B10 wires Reverb `lead.assigned`.
 */
class LeadAssigned
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly Lead $lead,
        public readonly int $assignedToUserId,
    ) {}
}
