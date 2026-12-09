<?php

namespace App\Policies;

use App\Enums\Role;
use App\Models\Lead;
use App\Models\User;
use App\Policies\Concerns\ResolvesBranchAndTeamAccess;

class LeadPolicy
{
    use ResolvesBranchAndTeamAccess;

    public function viewAny(User $user): bool
    {
        return $user->role === Role::SuperAdmin || $user->branch_id !== null;
    }

    public function view(User $user, Lead $lead): bool
    {
        $lead->loadMissing('assignedTo:id,team_id');

        return $this->canAccessOwnedRecord(
            user: $user,
            recordBranchId: $lead->branch_id,
            ownerId: $lead->assigned_to,
            ownerTeamId: $lead->assignedTo?->team_id,
        );
    }
}
