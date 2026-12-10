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
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Atomically claims and dispatches scheduled push reminders:
 * 1. Assigned follow-ups due within the next 5 minutes (at most once per task).
 * 2. Pending call dispositions older than 15 minutes (hourly, maximum 3 per call, stopped when saved).
 *
 * Uses a two-phase lease (`*_claimed_at`) so both caught exceptions and abrupt process crashes
 * between DB commit and queue dispatch recover automatically after the lease expires (2 minutes)
 * while still preventing concurrent scheduler duplicates.
 */
class SendScheduledPushReminders
{
    private const int MAX_PENDING_OUTCOME_REMINDERS = 3;

    private const int CLAIM_LEASE_SECONDS = 120;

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
        $leaseCutoff = $nowUtc->subSeconds(self::CLAIM_LEASE_SECONDS);

        $candidateIds = BranchScope::withoutBranchScope(function () use ($windowStart, $windowEnd, $leaseCutoff): array {
            return FollowUp::query()
                ->whereNotNull('assigned_to')
                ->whereNull('queue')
                ->where('status', '!=', FollowUpStatus::Completed->value)
                ->whereNull('due_reminder_sent_at')
                ->where(function ($query) use ($leaseCutoff): void {
                    $query->whereNull('due_reminder_claimed_at')
                        ->orWhere('due_reminder_claimed_at', '<=', $leaseCutoff);
                })
                ->where('due_at', '>=', $windowStart)
                ->where('due_at', '<=', $windowEnd)
                ->orderBy('id')
                ->pluck('id')
                ->all();
        });

        $dispatched = 0;

        foreach ($candidateIds as $followUpId) {
            $claimed = BranchScope::withoutBranchScope(function () use ($followUpId, $windowStart, $windowEnd, $nowUtc, $leaseCutoff): ?FollowUp {
                return DB::transaction(function () use ($followUpId, $windowStart, $windowEnd, $nowUtc, $leaseCutoff): ?FollowUp {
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
                        || ($followUp->due_reminder_claimed_at !== null && $followUp->due_reminder_claimed_at->gt($leaseCutoff))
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
                        'due_reminder_claimed_at' => $nowUtc,
                    ])->save();

                    return $followUp->fresh();
                }, attempts: 3);
            });

            if ($claimed !== null) {
                try {
                    DB::afterCommit(static fn () => FollowUpDue::dispatch($claimed));

                    BranchScope::withoutBranchScope(static function () use ($claimed, $nowUtc): void {
                        FollowUp::query()
                            ->whereKey($claimed->id)
                            ->where('due_reminder_claimed_at', $nowUtc)
                            ->update([
                                'due_reminder_sent_at' => $nowUtc,
                                'due_reminder_claimed_at' => null,
                            ]);
                    });

                    $dispatched++;
                } catch (Throwable $e) {
                    BranchScope::withoutBranchScope(static function () use ($claimed, $nowUtc): void {
                        FollowUp::query()
                            ->whereKey($claimed->id)
                            ->where('due_reminder_claimed_at', $nowUtc)
                            ->update(['due_reminder_claimed_at' => null]);
                    });

                    Log::warning('Released follow-up reminder lease after queue dispatch failure.', [
                        'follow_up_id' => $claimed->id,
                        'error_class' => $e::class,
                    ]);
                }
            }
        }

        return $dispatched;
    }

    private function dispatchPendingOutcomeReminders(CarbonImmutable $nowUtc): int
    {
        $ageCutoff = $nowUtc->subMinutes(15);
        $hourlyCutoff = $nowUtc->subHour();
        $leaseCutoff = $nowUtc->subSeconds(self::CLAIM_LEASE_SECONDS);

        $candidateIds = BranchScope::withoutBranchScope(function () use ($ageCutoff, $hourlyCutoff, $leaseCutoff): array {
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
                ->where(function ($query) use ($leaseCutoff): void {
                    $query->whereNull('pending_reminder_claimed_at')
                        ->orWhere('pending_reminder_claimed_at', '<=', $leaseCutoff);
                })
                ->orderBy('id')
                ->pluck('id')
                ->all();
        });

        $dispatched = 0;

        foreach ($candidateIds as $callId) {
            /** @var Call|null $claimed */
            $claimed = BranchScope::withoutBranchScope(function () use ($callId, $ageCutoff, $hourlyCutoff, $leaseCutoff, $nowUtc): ?Call {
                return DB::transaction(function () use ($callId, $ageCutoff, $hourlyCutoff, $leaseCutoff, $nowUtc): ?Call {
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
                        || ($call->pending_reminder_claimed_at !== null && $call->pending_reminder_claimed_at->gt($leaseCutoff))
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
                        'pending_reminder_claimed_at' => $nowUtc,
                    ])->save();

                    return $call->fresh();
                }, attempts: 3);
            });

            if ($claimed !== null) {
                $userId = (int) $claimed->employee_id;
                $recordId = (string) $claimed->id;

                try {
                    DB::afterCommit(static function () use ($userId, $recordId): void {
                        SendPushNotificationJob::dispatch($userId, PushNotificationType::PendingOutcome->value, $recordId);
                    });

                    BranchScope::withoutBranchScope(static function () use ($claimed, $nowUtc): void {
                        Call::query()
                            ->whereKey($claimed->id)
                            ->where('pending_reminder_claimed_at', $nowUtc)
                            ->update([
                                'pending_reminder_count' => $claimed->pending_reminder_count + 1,
                                'last_pending_reminder_at' => $nowUtc,
                                'pending_outcome_pushed_at' => $claimed->pending_outcome_pushed_at ?? $nowUtc,
                                'pending_reminder_claimed_at' => null,
                            ]);
                    });

                    $dispatched++;
                } catch (Throwable $e) {
                    BranchScope::withoutBranchScope(static function () use ($claimed, $nowUtc): void {
                        Call::query()
                            ->whereKey($claimed->id)
                            ->where('pending_reminder_claimed_at', $nowUtc)
                            ->update(['pending_reminder_claimed_at' => null]);
                    });

                    Log::warning('Released pending-outcome reminder lease after queue dispatch failure.', [
                        'call_id' => $claimed->id,
                        'error_class' => $e::class,
                    ]);
                }
            }
        }

        return $dispatched;
    }
}
