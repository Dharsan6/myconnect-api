<?php

namespace App\Listeners\Push;

use App\Enums\CallStatus;
use App\Enums\PushNotificationType;
use App\Events\CallDispositionRequired;
use App\Events\CallUpdated;
use App\Jobs\SendPushNotificationJob;
use App\Models\Call;
use App\Models\Scopes\BranchScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class SendPendingOutcomePush
{
    public function handle(CallUpdated|CallDispositionRequired $event): void
    {
        $call = $event->call;

        if (
            $call->employee_id === null
            || $call->status !== CallStatus::Ended
            || ! $call->disposition_required
            || $call->disposition_saved_at !== null
            || $call->pending_outcome_pushed_at !== null
        ) {
            return;
        }

        $claimedAt = CarbonImmutable::now('UTC');
        $claimed = DB::transaction(function () use ($call, $claimedAt): bool {
            return Call::query()
                ->withoutGlobalScope(BranchScope::class)
                ->whereKey($call->id)
                ->where('employee_id', $call->employee_id)
                ->where('status', CallStatus::Ended->value)
                ->where('disposition_required', true)
                ->whereNull('disposition_saved_at')
                ->whereNull('pending_outcome_pushed_at')
                ->update([
                    'pending_outcome_pushed_at' => $claimedAt,
                ]) === 1;
        });

        if (! $claimed) {
            return;
        }

        $userId = $call->employee_id;
        $callId = (string) $call->id;

        try {
            DB::afterCommit(static function () use ($userId, $callId): void {
                SendPushNotificationJob::dispatch($userId, PushNotificationType::PendingOutcome->value, $callId);
            });
        } catch (Throwable $e) {
            BranchScope::withoutBranchScope(static function () use ($call, $claimedAt): void {
                Call::query()
                    ->whereKey($call->id)
                    ->where('pending_outcome_pushed_at', $claimedAt)
                    ->update(['pending_outcome_pushed_at' => null]);
            });

            Log::warning('Restored pending_outcome_pushed_at after queue dispatch failure.', [
                'call_id' => $call->id,
                'error_class' => $e::class,
            ]);
        }
    }
}
