<?php

namespace App\Events;

use App\Models\Call;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Domain event emitted after a call reservation or disposition update commits.
 * B10 will wire this event to Laravel Reverb private channel broadcasting.
 */
class CallUpdated
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly Call $call,
    ) {}
}
