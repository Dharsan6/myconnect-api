<?php

namespace App\Policies;

use App\Enums\Role;
use App\Models\Interaction;
use App\Models\User;
use App\Policies\Concerns\ResolvesBranchAndTeamAccess;

class InteractionPolicy
{
    use ResolvesBranchAndTeamAccess;

    public function __construct(
        private readonly CustomerPolicy $customerPolicy,
    ) {}

    public function viewAny(User $user): bool
    {
        return $user->role === Role::SuperAdmin || $user->branch_id !== null;
    }

    public function view(User $user, Interaction $interaction): bool
    {
        if ($user->role === Role::SuperAdmin) {
            return true;
        }

        if (! $this->hasValidBranchAccess($user, $interaction->branch_id)) {
            return false;
        }

        if ($user->role === Role::BranchAdmin) {
            return true;
        }

        $interaction->loadMissing(['customer', 'employee:id,team_id']);

        if ($interaction->customer === null) {
            return $this->canAccessOwnedRecord(
                user: $user,
                recordBranchId: $interaction->branch_id,
                ownerId: $interaction->employee_id,
                ownerTeamId: $interaction->employee?->team_id,
            );
        }

        if (! $this->customerPolicy->view($user, $interaction->customer)) {
            return false;
        }

        if ($user->role === Role::TeamLeader) {
            return $interaction->employee_id === $user->id
                || ($user->team_id !== null && $interaction->employee?->team_id === $user->team_id);
        }

        return true;
    }
}
