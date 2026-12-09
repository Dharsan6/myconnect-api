<?php

namespace App\Actions\FollowUp;

use App\Enums\FollowUpStatus;
use App\Enums\InteractionType;
use App\Events\FollowUpChanged;
use App\Models\FollowUp;
use App\Models\Interaction;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class UpdateFollowUpAction
{
    /**
     * Complete or reschedule a follow-up atomically with row-level locking
     * and write the corresponding customer interaction when a customer exists.
     *
     * Note on unmatched-caller follow-ups (customer_id === null):
     * The B1 `interactions` schema requires a non-null `customer_id`, so follow-ups
     * without an associated customer update `follow_ups` (including `completed_at`)
     * without inventing a placeholder customer or writing an invalid interaction row.
     */
    public function execute(
        FollowUp $followUp,
        User $actor,
        string $action,
        ?string $dueAt = null,
        ?string $notes = null,
    ): FollowUp {
        $changed = false;

        $updated = DB::transaction(function () use ($followUp, $actor, $action, $dueAt, $notes, &$changed): FollowUp {
            /** @var FollowUp $locked */
            $locked = FollowUp::query()
                ->whereKey($followUp->id)
                ->lockForUpdate()
                ->firstOrFail();

            $nowUtc = CarbonImmutable::now('UTC');

            if ($action === 'complete') {
                // Idempotent repeated completion: never overwrite completed_at or duplicate interaction
                if ($locked->status === FollowUpStatus::Completed) {
                    return $locked->load(['customer:id,branch_id,name,phone']);
                }

                $locked->forceFill([
                    'status' => FollowUpStatus::Completed,
                    'completed_at' => $nowUtc,
                    'notes' => $notes !== null ? $notes : $locked->notes,
                ])->save();

                $this->recordInteraction(
                    followUp: $locked,
                    actor: $actor,
                    summary: $this->buildSummary('Follow-up completed', $notes),
                    occurredAt: $nowUtc,
                );

                $changed = true;

                return $locked->fresh(['customer:id,branch_id,name,phone']);
            }

            if ($action === 'reschedule') {
                if ($locked->status === FollowUpStatus::Completed) {
                    throw ValidationException::withMessages([
                        'action' => ['Completed follow-ups cannot be rescheduled.'],
                    ]);
                }

                $newDueAt = CarbonImmutable::parse((string) $dueAt)->utc();

                $locked->forceFill([
                    'status' => FollowUpStatus::Rescheduled,
                    'due_at' => $newDueAt,
                    'notes' => $notes !== null ? $notes : $locked->notes,
                ])->save();

                $this->recordInteraction(
                    followUp: $locked,
                    actor: $actor,
                    summary: $this->buildSummary(
                        'Follow-up rescheduled to '.$newDueAt->format('Y-m-d\TH:i:s\Z'),
                        $notes,
                    ),
                    occurredAt: $nowUtc,
                );

                $changed = true;

                return $locked->fresh(['customer:id,branch_id,name,phone']);
            }

            throw ValidationException::withMessages([
                'action' => ['The selected action is invalid.'],
            ]);
        });

        if ($changed) {
            DB::afterCommit(static fn () => FollowUpChanged::dispatch($updated, $action));
        }

        return $updated;
    }

    private function recordInteraction(
        FollowUp $followUp,
        User $actor,
        string $summary,
        CarbonImmutable $occurredAt,
    ): void {
        if ($followUp->customer_id === null) {
            return;
        }

        Interaction::query()->create([
            'branch_id' => $followUp->branch_id,
            'customer_id' => $followUp->customer_id,
            'type' => InteractionType::FollowUp,
            'call_id' => null,
            'follow_up_id' => $followUp->id,
            'employee_id' => $actor->id,
            'summary' => $summary,
            'occurred_at' => $occurredAt,
        ]);
    }

    private function buildSummary(string $prefix, ?string $notes): string
    {
        $trimmed = trim((string) $notes);

        return $trimmed !== '' ? "{$prefix}: {$trimmed}" : $prefix;
    }
}
