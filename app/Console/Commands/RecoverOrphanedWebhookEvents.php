<?php

namespace App\Console\Commands;

use App\Jobs\ProcessPlivoWebhookEvent;
use App\Models\WebhookEvent;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Finds unprocessed Plivo webhook_events left orphaned by queue failures or worker crashes
 * and safely re-dispatches ProcessPlivoWebhookEvent after a bounded lease window.
 */
class RecoverOrphanedWebhookEvents extends Command
{
    protected $signature = 'webhooks:recover-orphaned {--stale-seconds=30 : Minimum seconds since last dispatch before re-queueing}';

    protected $description = 'Re-dispatch orphaned unprocessed Plivo webhook events safely';

    public function handle(): int
    {
        $staleSeconds = max(10, (int) $this->option('stale-seconds'));
        $nowUtc = CarbonImmutable::now('UTC');
        $cutoff = $nowUtc->subSeconds($staleSeconds);

        $candidateIds = WebhookEvent::query()
            ->whereNull('processed_at')
            ->where(function ($q) use ($cutoff): void {
                $q->whereNull('last_dispatched_at')
                    ->orWhere('last_dispatched_at', '<=', $cutoff);
            })
            ->orderBy('id')
            ->limit(100)
            ->pluck('id');

        $requeued = 0;

        foreach ($candidateIds as $eventId) {
            $claimed = DB::transaction(function () use ($eventId, $cutoff, $nowUtc): bool {
                /** @var WebhookEvent|null $event */
                $event = WebhookEvent::query()->whereKey($eventId)->lockForUpdate()->first();
                if ($event === null || $event->processed_at !== null) {
                    return false;
                }

                if ($event->last_dispatched_at !== null && $event->last_dispatched_at->gt($cutoff)) {
                    return false;
                }

                $event->forceFill(['last_dispatched_at' => $nowUtc])->save();

                return true;
            });

            if (! $claimed) {
                continue;
            }

            try {
                ProcessPlivoWebhookEvent::dispatch((int) $eventId);
                $requeued++;
            } catch (Throwable $e) {
                WebhookEvent::query()
                    ->whereKey($eventId)
                    ->whereNull('processed_at')
                    ->update([
                        'last_dispatched_at' => null,
                        'last_error' => substr($e->getMessage(), 0, 250),
                    ]);

                Log::error('Failed to re-dispatch orphaned webhook event', [
                    'webhook_event_id' => $eventId,
                    'error_class' => $e::class,
                ]);
            }
        }

        $this->info("Re-queued {$requeued} orphaned webhook event(s).");

        return self::SUCCESS;
    }
}
