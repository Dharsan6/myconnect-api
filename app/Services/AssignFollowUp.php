<?php

namespace App\Services;

use App\Enums\FollowUpStatus;
use App\Enums\Role;
use App\Events\FollowUpChanged;
use App\Models\FollowUp;
use App\Models\Scopes\BranchScope;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Authoritatively assigns or reassigns a FollowUp to an active employee inside one
 * transaction, dispatching `FollowUpChanged` after commit.
 */
class AssignFollowUp
{
    public function execute(FollowUp $followUp, User $assignee, ?User $actor = null): FollowUp
    {
        if (! $assignee->is_active || $assignee->branch_id === null) {
            throw new AuthorizationException('Target employee must be active and belong to a branch.');
        }

        if ($followUp->branch_id !== null && $followUp->branch_id !== $assignee->branch_id) {
            throw new AuthorizationException('Cannot assign a follow-up across branches.');
        }

        if ($actor !== null) {
            $this->authorizeActor($actor, $followUp, $assignee);
        }

        $changed = false;

        $updated = DB::transaction(function () use ($followUp, $assignee, &$changed): FollowUp {
            /** @var FollowUp $locked */
            $locked = FollowUp::query()
                ->withoutGlobalScope(BranchScope::class)
                ->whereKey($followUp->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status === FollowUpStatus::Completed) {
                throw ValidationException::withMessages([
                    'follow_up' => ['Completed follow-ups cannot be reassigned.'],
                ]);
            }

            if ($locked->assigned_to !== $assignee->id || $locked->queue !== null) {
                $locked->forceFill([
                    'branch_id' => $locked->branch_id ?? $assignee->branch_id,
                    'assigned_to' => $assignee->id,
                    'queue' => null,
                ])->save();

                $changed = true;
            }

            return $locked->fresh();
        });

        if ($changed) {
            DB::afterCommit(static fn () => FollowUpChanged::dispatch($updated, 'reassigned'));
        }

        return $updated;
    }

    private function authorizeActor(User $actor, FollowUp $followUp, User $assignee): void
    {
        if ($actor->role === Role::SuperAdmin) {
            return;
        }

        if ($actor->branch_id === null || $actor->branch_id !== $assignee->branch_id) {
            throw new AuthorizationException('Cross-branch follow-up reassignment is forbidden.');
        }

        if ($followUp->branch_id !== null && $followUp->branch_id !== $actor->branch_id) {
            throw new AuthorizationException('Cross-branch follow-up reassignment is forbidden.');
        }

        if ($actor->role === Role::BranchAdmin) {
            return;
        }

        if ($actor->role === Role::TeamLeader && $actor->team_id !== null && $assignee->team_id === $actor->team_id) {
            return;
        }

        throw new AuthorizationException('You are not authorized to reassign this follow-up.');
    }
}
