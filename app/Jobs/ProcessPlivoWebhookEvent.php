<?php

namespace App\Jobs;

use App\Services\Telephony\ProcessPlivoCallWebhook;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Processes persisted authenticated Plivo status callbacks asynchronously.
 * Safe to retry on transient DB errors; skips cleanly once `processed_at` is set.
 */
class ProcessPlivoWebhookEvent implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(
        public readonly int $webhookEventId,
    ) {}

    public function handle(ProcessPlivoCallWebhook $processor): void
    {
        $processor->processEvent($this->webhookEventId);
    }
}
