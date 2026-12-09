<?php

namespace App\Policies;

use App\Enums\Role;
use App\Models\FollowUp;
use App\Models\User;
use App\Policies\Concerns\ResolvesBranchAndTeamAccess;

class FollowUpPolicy
{
    use ResolvesBranchAndTeamAccess;

    public function viewAny(User $user): bool
    {
        return $user->role === Role::SuperAdmin || $user->branch_id !== null;
    }

    public function view(User $user, FollowUp $followUp): bool
    {
        $followUp->loadMissing('assignedTo:id,team_id');

        return $this->canAccessOwnedRecord(
            user: $user,
            recordBranchId: $followUp->branch_id,
            ownerId: $followUp->assigned_to,
            ownerTeamId: $followUp->assignedTo?->team_id,
        );
    }

    public function update(User $user, FollowUp $followUp): bool
    {
        return $this->view($user, $followUp);
    }
}
