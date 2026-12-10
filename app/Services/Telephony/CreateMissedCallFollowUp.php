<?php

namespace App\Services\Telephony;

use App\Enums\CallDirection;
use App\Enums\CallStatus;
use App\Enums\FollowUpQueue;
use App\Enums\FollowUpReason;
use App\Enums\FollowUpStatus;
use App\Events\FollowUpChanged;
use App\Events\MissedCallCreated;
use App\Models\Call;
use App\Models\FollowUp;
use App\Models\Scopes\BranchScope;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Creates at most one missed-call FollowUp for an unconnected inbound call inside an atomic
 * transaction, enforcing UNIQUE(follow_ups.source_call_id) and queue routing rules:
 *
 * 1. Assigned to employee (`assigned_to = call.employee_id`, `queue = null`) when routed to employee.
 * 2. Routed to branch queue (`branch_id = call.branch_id`, `assigned_to = null`, `queue = branch`) when branch is known but employee assignment is unavailable.
 * 3. Routed to organization intake queue (`branch_id = null`, `assigned_to = null`, `queue = organization`) when branch is unknown.
 */
class CreateMissedCallFollowUp
{
    public function execute(
        Call $call,
        ?CallStatus $terminalStatus = null,
        ?string $notes = null,
    ): ?FollowUp {
        $result = BranchScope::withoutBranchScope(function () use ($call, $terminalStatus, $notes): array {
            $createInsideTransaction = function () use ($call, $terminalStatus, $notes): array {
                /** @var Call|null $lockedCall */
                $lockedCall = Call::query()
                    ->whereKey($call->id)
                    ->lockForUpdate()
                    ->first();

                if ($lockedCall === null || $lockedCall->direction !== CallDirection::Inbound) {
                    return ['follow_up' => null, 'created' => false];
                }

                // Never create a missed-call callback for an already answered/connected call
                if (
                    $lockedCall->answered_at !== null
                    || in_array($lockedCall->status, [CallStatus::Answered, CallStatus::Ended], true)
                ) {
                    return ['follow_up' => null, 'created' => false];
                }

                $existing = FollowUp::query()
                    ->where('source_call_id', $lockedCall->id)
                    ->first();

                if ($existing !== null) {
                    if ($lockedCall->missed_call_processed_at === null) {
                        $lockedCall->forceFill([
                            'missed_call_processed_at' => CarbonImmutable::now('UTC'),
                        ])->save();
                    }

                    return ['follow_up' => $existing, 'created' => false];
                }

                $nowUtc = CarbonImmutable::now('UTC');

                if ($terminalStatus !== null && ! in_array($lockedCall->status, [CallStatus::Ended, CallStatus::Answered], true)) {
                    $lockedCall->forceFill([
                        'status' => $terminalStatus,
                        'ended_at' => $lockedCall->ended_at ?? $nowUtc,
                        'b_leg_reconciled_at' => $lockedCall->b_leg_reconciled_at ?? $nowUtc,
                        'disposition_required' => false,
                    ]);
                }

                [$assignedTo, $queue] = $this->resolveQueueTarget($lockedCall);

                try {
                    $followUp = FollowUp::query()->create([
                        'branch_id' => $lockedCall->branch_id,
                        'assigned_to' => $assignedTo,
                        'queue' => $queue,
                        'lead_id' => $lockedCall->lead_id,
                        'customer_id' => $lockedCall->customer_id,
                        'callback_phone' => $lockedCall->counterparty_phone,
                        'due_at' => $nowUtc,
                        'status' => FollowUpStatus::Scheduled,
                        'reason' => FollowUpReason::MissedCall,
                        'notes' => $notes ?? 'Missed inbound call requiring callback.',
                        'source_call_id' => $lockedCall->id,
                    ]);
                } catch (UniqueConstraintViolationException $e) {
                    $concurrent = FollowUp::query()
                        ->where('source_call_id', $lockedCall->id)
                        ->first();

                    if ($concurrent !== null) {
                        return ['follow_up' => $concurrent, 'created' => false];
                    }

                    throw $e;
                } catch (QueryException $e) {
                    if ((string) ($e->errorInfo[0] ?? '') === '23000') {
                        $concurrent = FollowUp::query()
                            ->where('source_call_id', $lockedCall->id)
                            ->first();

                        if ($concurrent !== null) {
                            return ['follow_up' => $concurrent, 'created' => false];
                        }
                    }

                    throw $e;
                }

                $lockedCall->forceFill([
                    'missed_call_processed_at' => $nowUtc,
                ])->save();

                return ['follow_up' => $followUp, 'created' => true];
            };

            if (DB::transactionLevel() > 0) {
                return $createInsideTransaction();
            }

            return DB::transaction($createInsideTransaction);
        });

        if ($result['created'] && $result['follow_up'] !== null) {
            /** @var FollowUp $followUp */
            $followUp = $result['follow_up'];
            DB::afterCommit(static function () use ($followUp): void {
                MissedCallCreated::dispatch($followUp);
                FollowUpChanged::dispatch($followUp, 'created');
            });
        }

        return $result['follow_up'];
    }

    /**
     * @return array{0: int|null, 1: FollowUpQueue|null}
     */
    private function resolveQueueTarget(Call $call): array
    {
        if ($call->branch_id === null) {
            return [null, FollowUpQueue::Organization];
        }

        if ($call->employee_id !== null) {
            $employeeExists = User::query()
                ->whereKey($call->employee_id)
                ->where('branch_id', $call->branch_id)
                ->exists();

            if ($employeeExists) {
                return [$call->employee_id, null];
            }
        }

        return [null, FollowUpQueue::Branch];
    }
}
