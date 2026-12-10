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
        if (! $user->is_active) {
            return false;
        }

        if ($user->role === Role::SuperAdmin) {
            return true;
        }

        return $user->role === Role::BranchAdmin && $user->branch_id !== null;
    }

    public function view(User $user, Recording $recording): bool
    {
        if (! $user->is_active) {
            return false;
        }

        if ($user->role === Role::SuperAdmin) {
            return true;
        }

        return $user->role === Role::BranchAdmin
            && $recording->branch_id !== null
            && $this->hasValidBranchAccess($user, $recording->branch_id);
    }
}
