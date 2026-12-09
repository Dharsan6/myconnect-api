<?php

namespace App\Jobs;

use App\Models\WebhookEvent;
use App\Services\Telephony\ProcessPlivoCallWebhook;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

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

    public function failed(Throwable $exception): void
    {
        WebhookEvent::query()
            ->whereKey($this->webhookEventId)
            ->whereNull('processed_at')
            ->update([
                'last_dispatched_at' => null,
                'last_error' => substr($exception->getMessage(), 0, 250),
            ]);
    }
}
