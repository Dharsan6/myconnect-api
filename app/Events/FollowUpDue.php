<?php

namespace App\Events;

use App\Models\FollowUp;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Domain event emitted when a follow-up enters its due-reminder window.
 */
class FollowUpDue
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly FollowUp $followUp,
    ) {}
}
