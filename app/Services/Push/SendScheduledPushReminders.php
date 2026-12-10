<?php

namespace App\Services\Push;

use App\Enums\FollowUpStatus;
use App\Enums\PushNotificationType;
use App\Events\FollowUpDue;
use App\Jobs\SendPushNotificationJob;
use App\Models\Call;
use App\Models\FollowUp;
use App\Models\Scopes\BranchScope;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Atomically claims and dispatches scheduled push reminders:
 * 1. Assigned follow-ups due within the next 5 minutes (at most once per task).
 * 2. Pending call dispositions older than 15 minutes (hourly, maximum 3 per call, stopped when saved).
 */
class SendScheduledPushReminders
{
    private const int MAX_PENDING_OUTCOME_REMINDERS = 3;

    /**
     * @return array{follow_up_reminders: int, pending_outcome_reminders: int}
     */
    public function execute(?CarbonImmutable $now = null): array
    {
        $nowUtc = ($now ?? CarbonImmutable::now('UTC'))->utc();

        $followUpCount = $this->dispatchFollowUpDueReminders($nowUtc);
        $pendingOutcomeCount = $this->dispatchPendingOutcomeReminders($nowUtc);

        return [
            'follow_up_reminders' => $followUpCount,
            'pending_outcome_reminders' => $pendingOutcomeCount,
        ];
    }

    private function dispatchFollowUpDueReminders(CarbonImmutable $nowUtc): int
    {
        $windowStart = $nowUtc->subSeconds(59);
        $windowEnd = $nowUtc->addMinutes(5);

        $candidateIds = BranchScope::withoutBranchScope(function () use ($windowStart, $windowEnd): array {
            return FollowUp::query()
                ->whereNotNull('assigned_to')
                ->whereNull('queue')
                ->where('status', '!=', FollowUpStatus::Completed->value)
                ->whereNull('due_reminder_sent_at')
                ->where('due_at', '>=', $windowStart)
                ->where('due_at', '<=', $windowEnd)
                ->orderBy('id')
                ->pluck('id')
                ->all();
        });

        $dispatched = 0;

        foreach ($candidateIds as $followUpId) {
            $claimed = BranchScope::withoutBranchScope(function () use ($followUpId, $windowStart, $windowEnd, $nowUtc): ?FollowUp {
                return DB::transaction(function () use ($followUpId, $windowStart, $windowEnd, $nowUtc): ?FollowUp {
                    /** @var FollowUp|null $followUp */
                    $followUp = FollowUp::query()
                        ->whereKey($followUpId)
                        ->lockForUpdate()
                        ->first();

                    if (
                        $followUp === null
                        || $followUp->assigned_to === null
                        || $followUp->queue !== null
                        || $followUp->status === FollowUpStatus::Completed
                        || $followUp->due_reminder_sent_at !== null
                        || $followUp->due_at->lt($windowStart)
                        || $followUp->due_at->gt($windowEnd)
                    ) {
                        return null;
                    }

                    $assigneeActive = User::query()
                        ->whereKey($followUp->assigned_to)
                        ->where('is_active', true)
                        ->exists();

                    if (! $assigneeActive) {
                        return null;
                    }

                    $followUp->forceFill([
                        'due_reminder_sent_at' => $nowUtc,
                    ])->save();

                    return $followUp->fresh();
                }, attempts: 3);
            });

            if ($claimed !== null) {
                DB::afterCommit(static fn () => FollowUpDue::dispatch($claimed));
                $dispatched++;
            }
        }

        return $dispatched;
    }

    private function dispatchPendingOutcomeReminders(CarbonImmutable $nowUtc): int
    {
        $ageCutoff = $nowUtc->subMinutes(15);
        $hourlyCutoff = $nowUtc->subHour();

        $candidateIds = BranchScope::withoutBranchScope(function () use ($ageCutoff, $hourlyCutoff): array {
            return Call::query()
                ->whereNotNull('employee_id')
                ->where('disposition_required', true)
                ->whereNull('disposition_saved_at')
                ->where('pending_reminder_count', '<', self::MAX_PENDING_OUTCOME_REMINDERS)
                ->whereRaw('COALESCE(ended_at, answered_at, created_at) <= ?', [$ageCutoff->toDateTimeString()])
                ->where(function ($query) use ($hourlyCutoff): void {
                    $query->whereNull('last_pending_reminder_at')
                        ->orWhere('last_pending_reminder_at', '<=', $hourlyCutoff);
                })
                ->orderBy('id')
                ->pluck('id')
                ->all();
        });

        $dispatched = 0;

        foreach ($candidateIds as $callId) {
            $claimed = BranchScope::withoutBranchScope(function () use ($callId, $ageCutoff, $hourlyCutoff, $nowUtc): ?Call {
                return DB::transaction(function () use ($callId, $ageCutoff, $hourlyCutoff, $nowUtc): ?Call {
                    /** @var Call|null $call */
                    $call = Call::query()
                        ->whereKey($callId)
                        ->lockForUpdate()
                        ->first();

                    if (
                        $call === null
                        || $call->employee_id === null
                        || ! $call->disposition_required
                        || $call->disposition_saved_at !== null
                        || $call->pending_reminder_count >= self::MAX_PENDING_OUTCOME_REMINDERS
                    ) {
                        return null;
                    }

                    $baselineTime = ($call->ended_at ?? $call->answered_at ?? $call->created_at)?->utc();
                    if ($baselineTime === null || $baselineTime->gt($ageCutoff)) {
                        return null;
                    }

                    if ($call->last_pending_reminder_at !== null && $call->last_pending_reminder_at->utc()->gt($hourlyCutoff)) {
                        return null;
                    }

                    $employeeActive = User::query()
                        ->whereKey($call->employee_id)
                        ->where('is_active', true)
                        ->exists();

                    if (! $employeeActive) {
                        return null;
                    }

                    $call->forceFill([
                        'pending_reminder_count' => $call->pending_reminder_count + 1,
                        'last_pending_reminder_at' => $nowUtc,
                        'pending_outcome_pushed_at' => $call->pending_outcome_pushed_at ?? $nowUtc,
                    ])->save();

                    return $call->fresh();
                }, attempts: 3);
            });

            if ($claimed !== null) {
                $userId = (int) $claimed->employee_id;
                $recordId = (string) $claimed->id;

                DB::afterCommit(static function () use ($userId, $recordId): void {
                    SendPushNotificationJob::dispatch($userId, PushNotificationType::PendingOutcome->value, $recordId);
                });
                $dispatched++;
            }
        }

        return $dispatched;
    }
}
