<?php

namespace App\Policies;

use App\Enums\Role;
use App\Models\Call;
use App\Models\User;
use App\Policies\Concerns\ResolvesBranchAndTeamAccess;

class CallPolicy
{
    use ResolvesBranchAndTeamAccess;

    public function viewAny(User $user): bool
    {
        return $user->role === Role::SuperAdmin || $user->branch_id !== null;
    }

    public function view(User $user, Call $call): bool
    {
        $call->loadMissing('employee:id,team_id');

        return $this->canAccessOwnedRecord(
            user: $user,
            recordBranchId: $call->branch_id,
            ownerId: $call->employee_id,
            ownerTeamId: $call->employee?->team_id,
        );
    }
}
