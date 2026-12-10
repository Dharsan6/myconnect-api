<?php

namespace App\Jobs;

use App\Contracts\PushNotifier;
use App\Enums\CallStatus;
use App\Enums\FollowUpStatus;
use App\Enums\PushNotificationType;
use App\Enums\Role;
use App\Exceptions\TransientPushException;
use App\Models\Call;
use App\Models\FollowUp;
use App\Models\Lead;
use App\Models\Scopes\BranchScope;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Delivers high-priority data-only FCM notifications asynchronously on Redis queue workers.
 * Never holds database locks across external Firebase network requests and deduplicates
 * already-succeeded device tokens during partial-failure retries.
 */
class SendPushNotificationJob implements ShouldQueue, ShouldQueueAfterCommit
{
    use Queueable;

    public int $tries = 3;

    /**
     * @var list<int>
     */
    public array $backoff = [10, 60];

    public string $deliveryId;

    public function __construct(
        public readonly int $userId,
        public readonly string $notificationType,
        public readonly string $recordId,
        ?string $deliveryId = null,
    ) {
        $this->deliveryId = $deliveryId ?? (string) Str::uuid();
    }

    public function handle(PushNotifier $notifier): void
    {
        $type = PushNotificationType::from($this->notificationType);

        $user = User::query()->whereKey($this->userId)->first();
        if ($user === null || ! $user->is_active) {
            return;
        }

        if (! $this->isStillRelevantAndAuthorized($user, $type)) {
            return;
        }

        $cacheKey = 'push:delivered:'.$this->deliveryId;
        /** @var list<string> $alreadyDeliveredHashes */
        $alreadyDeliveredHashes = Cache::get($cacheKey, []);

        $onlyTokens = null;
        if ($alreadyDeliveredHashes !== []) {
            $currentTokens = $user->deviceTokens()
                ->where('user_id', $user->id)
                ->pluck('fcm_token')
                ->filter(static fn ($token): bool => is_string($token) && trim($token) !== '')
                ->values()
                ->all();

            $onlyTokens = array_values(array_filter(
                $currentTokens,
                static fn (string $token): bool => ! in_array(hash('sha256', $token), $alreadyDeliveredHashes, true),
            ));

            if ($onlyTokens === []) {
                Cache::forget($cacheKey);

                return;
            }
        }

        try {
            $notifier->sendToUser($user, $type, $this->recordId, $onlyTokens);
            Cache::forget($cacheKey);
        } catch (TransientPushException $e) {
            if ($e->succeededTokens !== []) {
                $newHashes = array_map(
                    static fn (string $token): string => hash('sha256', $token),
                    $e->succeededTokens,
                );
                $merged = array_values(array_unique(array_merge($alreadyDeliveredHashes, $newHashes)));
                Cache::put($cacheKey, $merged, now()->addHours(24));
            }

            if ($this->attempts() < $this->tries) {
                throw $e;
            }

            Cache::forget($cacheKey);
            Log::warning('FCM temporary delivery retries exhausted.', [
                'user_id' => $this->userId,
                'type' => $type->value,
                'id' => $this->recordId,
            ]);
        } catch (Throwable $e) {
            Cache::forget($cacheKey);
            Log::warning('FCM permanent notification delivery failure.', [
                'user_id' => $this->userId,
                'type' => $type->value,
                'id' => $this->recordId,
                'error_class' => $e::class,
            ]);
        }
    }

    private function isStillRelevantAndAuthorized(User $user, PushNotificationType $type): bool
    {
        return BranchScope::withoutBranchScope(function () use ($user, $type): bool {
            $id = (int) $this->recordId;
            $branchMatch = static fn ($query) => $user->role === Role::SuperAdmin
                ? $query
                : ($user->branch_id === null ? $query->whereRaw('1 = 0') : $query->where('branch_id', $user->branch_id));

            return match ($type) {
                PushNotificationType::LeadAssigned => $branchMatch(Lead::query())
                    ->whereKey($id)
                    ->where('assigned_to', $user->id)
                    ->exists(),

                PushNotificationType::FollowUpDue, PushNotificationType::MissedCall => $branchMatch(FollowUp::query())
                    ->whereKey($id)
                    ->where('assigned_to', $user->id)
                    ->whereNull('queue')
                    ->where('status', '!=', FollowUpStatus::Completed->value)
                    ->exists(),

                PushNotificationType::PendingOutcome => $branchMatch(Call::query())
                    ->whereKey($id)
                    ->where('employee_id', $user->id)
                    ->where('disposition_required', true)
                    ->whereNull('disposition_saved_at')
                    ->exists(),

                PushNotificationType::InboundCall => $branchMatch(Call::query())
                    ->whereKey($id)
                    ->where('employee_id', $user->id)
                    ->whereIn('status', [CallStatus::Reserved->value, CallStatus::Connecting->value, CallStatus::Answered->value])
                    ->exists(),
            };
        });
    }

    public function failed(Throwable $exception): void
    {
        Log::error('SendPushNotificationJob permanently failed', [
            'job' => 'SendPushNotificationJob',
            'user_id' => $this->userId,
            'notification_type' => $this->notificationType,
            'record_id' => $this->recordId,
            'error_class' => $exception::class,
        ]);
    }
}
