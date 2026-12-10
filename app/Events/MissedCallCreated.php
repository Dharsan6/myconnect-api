<?php

namespace App\Events;

use App\Models\FollowUp;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Domain event emitted after a missed inbound call creates a callback follow-up task.
 * B9 will trigger `missed_call` push notifications when assigned to an employee.
 */
class MissedCallCreated
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly FollowUp $followUp,
    ) {}
}
