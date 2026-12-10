<?php

namespace App\Policies\Concerns;

use App\Enums\Role;
use App\Models\User;

trait ResolvesBranchAndTeamAccess
{
    protected function hasValidBranchAccess(User $user, ?int $recordBranchId): bool
    {
        if ($user->role === Role::SuperAdmin) {
            return true;
        }

        if ($recordBranchId === null) {
            return false;
        }

        return $user->branch_id !== null && $user->branch_id === $recordBranchId;
    }

    protected function canAccessOwnedRecord(
        User $user,
        ?int $recordBranchId,
        ?int $ownerId,
        ?int $ownerTeamId,
    ): bool {
        if ($user->role === Role::SuperAdmin) {
            return true;
        }

        if (! $this->hasValidBranchAccess($user, $recordBranchId)) {
            return false;
        }

        return match ($user->role) {
            Role::BranchAdmin => true,
            Role::TeamLeader => ($ownerId !== null && $ownerId === $user->id)
                || ($user->team_id !== null && $ownerTeamId !== null && $ownerTeamId === $user->team_id),
            Role::Employee => $ownerId !== null && $ownerId === $user->id,
        };
    }
}
