<?php

namespace App\Policies;

use App\Enums\Role;
use App\Models\Recording;
use App\Models\User;
use App\Policies\Concerns\ResolvesBranchAndTeamAccess;

class RecordingPolicy
{
    use ResolvesBranchAndTeamAccess;

    public function viewAny(User $user): bool
    {
        if ($user->role === Role::SuperAdmin) {
            return true;
        }

        return $user->role === Role::BranchAdmin && $user->branch_id !== null;
    }

    public function view(User $user, Recording $recording): bool
    {
        if ($user->role === Role::SuperAdmin) {
            return true;
        }

        return $user->role === Role::BranchAdmin
            && $this->hasValidBranchAccess($user, $recording->branch_id);
    }
}
