<?php

namespace App\Services\Telephony;

use App\Jobs\ProcessPlivoWebhookEvent;
use App\Models\WebhookEvent;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Re-dispatches persisted `webhook_events` rows left unprocessed (`processed_at IS NULL`)
 * due to a queue outage or crash between DB commit and queue push.
 */
class RecoverUnprocessedWebhookEvents
{
    public function recover(int $staleSeconds = 10, int $limit = 100): int
    {
        $cutoff = CarbonImmutable::now('UTC')->subSeconds(max(0, $staleSeconds));

        $eventIdsToDispatch = DB::transaction(function () use ($cutoff, $limit): array {
            $nowUtc = CarbonImmutable::now('UTC');

            $events = WebhookEvent::query()
                ->where('provider', 'plivo')
                ->whereNull('processed_at')
                ->where(function ($query) use ($cutoff): void {
                    $query->whereNull('last_dispatched_at')
                        ->orWhere('last_dispatched_at', '<=', $cutoff);
                })
                ->orderBy('id')
                ->limit($limit)
                ->lockForUpdate()
                ->get();

            $ids = [];
            foreach ($events as $event) {
                $event->forceFill(['last_dispatched_at' => $nowUtc])->save();
                $ids[] = $event->id;
            }

            return $ids;
        });

        foreach ($eventIdsToDispatch as $id) {
            ProcessPlivoWebhookEvent::dispatch($id);
        }

        return count($eventIdsToDispatch);
    }
}
