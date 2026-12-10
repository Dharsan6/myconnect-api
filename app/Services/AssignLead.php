<?php

namespace App\Services;

use App\Events\LeadAssigned;
use App\Models\Lead;
use App\Models\Scopes\BranchScope;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Assigns or reassigns a Lead inside a transaction and dispatches LeadAssigned after commit.
 */
class AssignLead
{
    public function execute(Lead $lead, User $assignee): Lead
    {
        if (! $assignee->is_active) {
            throw new AuthorizationException('Cannot assign a lead to an inactive user.');
        }

        if ($assignee->branch_id === null || $lead->branch_id !== $assignee->branch_id) {
            throw new AuthorizationException('Cannot assign a lead across branches.');
        }

        $changed = false;

        $updated = DB::transaction(function () use ($lead, $assignee, &$changed): Lead {
            /** @var Lead $lockedLead */
            $lockedLead = Lead::query()
                ->withoutGlobalScope(BranchScope::class)
                ->whereKey($lead->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedLead->assigned_to !== $assignee->id) {
                $lockedLead->forceFill([
                    'assigned_to' => $assignee->id,
                ])->save();
                $changed = true;
            }

            return $lockedLead->fresh();
        });

        if ($changed) {
            DB::afterCommit(static fn () => LeadAssigned::dispatch($updated, $assignee->id));
        }

        return $updated;
    }
}
