<?php

namespace App\Services\Telephony;

use App\Jobs\ProcessPlivoWebhookEvent;
use App\Models\WebhookEvent;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Shared persistence, deduplication, and queue dispatch service for authenticated Plivo webhooks.
 */
class WebhookEventDispatcher
{
    public function __construct(
        private readonly PlivoWebhookPayloadSanitizer $sanitizer,
    ) {}

    /**
     * @param  array<string, mixed>  $sanitized
     */
    public function recordSynchronous(string $uniqueKey, array $sanitized): void
    {
        $nowUtc = CarbonImmutable::now('UTC');

        try {
            WebhookEvent::query()->create([
                'provider' => 'plivo',
                'unique_key' => $uniqueKey,
                'payload' => $sanitized,
                'processed_at' => $nowUtc,
                'last_dispatched_at' => $nowUtc,
            ]);
        } catch (UniqueConstraintViolationException) {
            // Safe concurrent duplicate
        } catch (QueryException $e) {
            if (! $this->isDuplicateKeyException($e)) {
                throw $e;
            }
        }
    }

    public function persistAndQueue(Request $request, string $handler): void
    {
        $sanitized = $this->sanitizer->sanitize($request, $handler);
        $uniqueKey = $this->sanitizer->uniqueKey($handler, $sanitized);
        $nowUtc = CarbonImmutable::now('UTC');

        $eventToDispatch = DB::transaction(function () use ($sanitized, $uniqueKey, $nowUtc): ?int {
            // Read without FOR UPDATE first so distinct unique keys never contend on gap locks
            $existing = WebhookEvent::query()->where('unique_key', $uniqueKey)->first();

            if ($existing === null) {
                try {
                    $created = WebhookEvent::query()->create([
                        'provider' => 'plivo',
                        'unique_key' => $uniqueKey,
                        'payload' => $sanitized,
                        'processed_at' => null,
                        'last_dispatched_at' => $nowUtc,
                    ]);

                    return $created->id;
                } catch (UniqueConstraintViolationException) {
                    // Concurrent writer inserted the same unique_key; fall through to locked read
                } catch (QueryException $e) {
                    if (! $this->isDuplicateKeyException($e)) {
                        throw $e;
                    }
                }
            }

            /** @var WebhookEvent|null $lockedExisting */
            $lockedExisting = WebhookEvent::query()
                ->where('unique_key', $uniqueKey)
                ->lockForUpdate()
                ->first();

            if ($lockedExisting === null || $lockedExisting->processed_at !== null) {
                return null;
            }

            // Re-dispatch only if previous queue push failed or stalled > 10s
            if ($lockedExisting->last_dispatched_at === null || $lockedExisting->last_dispatched_at->lte($nowUtc->subSeconds(10))) {
                $lockedExisting->forceFill(['last_dispatched_at' => $nowUtc])->save();

                return $lockedExisting->id;
            }

            return null;
        }, attempts: 3);

        if ($eventToDispatch !== null) {
            try {
                ProcessPlivoWebhookEvent::dispatch($eventToDispatch);
            } catch (\Throwable $e) {
                WebhookEvent::query()
                    ->whereKey($eventToDispatch)
                    ->whereNull('processed_at')
                    ->update([
                        'last_dispatched_at' => null,
                        'last_error' => substr($e->getMessage(), 0, 250),
                    ]);
            }
        }
    }

    private function isDuplicateKeyException(QueryException $e): bool
    {
        $sqlState = (string) ($e->errorInfo[0] ?? '');
        $driverCode = (int) ($e->errorInfo[1] ?? 0);

        return $sqlState === '23000' && in_array($driverCode, [1062, 19], true);
    }
}
