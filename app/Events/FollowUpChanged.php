<?php

namespace App\Events;

use App\Models\FollowUp;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Domain event emitted after a follow-up is completed or rescheduled.
 * B10 will wire this event to Laravel Reverb private channel broadcasting.
 */
class FollowUpChanged
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly FollowUp $followUp,
        public readonly string $action,
    ) {}
}
