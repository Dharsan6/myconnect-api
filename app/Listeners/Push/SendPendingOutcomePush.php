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

        $claimed = DB::transaction(function () use ($call): bool {
            return Call::query()
                ->withoutGlobalScope(BranchScope::class)
                ->whereKey($call->id)
                ->where('employee_id', $call->employee_id)
                ->where('status', CallStatus::Ended->value)
                ->where('disposition_required', true)
                ->whereNull('disposition_saved_at')
                ->whereNull('pending_outcome_pushed_at')
                ->update([
                    'pending_outcome_pushed_at' => CarbonImmutable::now('UTC'),
                ]) === 1;
        });

        if (! $claimed) {
            return;
        }

        $userId = $call->employee_id;
        $callId = (string) $call->id;

        DB::afterCommit(static function () use ($userId, $callId): void {
            SendPushNotificationJob::dispatch($userId, PushNotificationType::PendingOutcome->value, $callId);
        });
    }
}
