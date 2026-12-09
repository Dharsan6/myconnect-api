<?php

namespace App\Events;

use App\Models\Call;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Domain event emitted when a customer-answered call requires a mandatory disposition.
 * B10 will wire this event to Laravel Reverb private channel broadcasting.
 */
class CallDispositionRequired
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly Call $call,
    ) {}
}
