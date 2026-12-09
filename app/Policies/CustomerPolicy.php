<?php

namespace App\Policies;

use App\Enums\Role;
use App\Models\Customer;
use App\Models\User;
use App\Policies\Concerns\ResolvesBranchAndTeamAccess;
use Illuminate\Database\Eloquent\Builder;

class CustomerPolicy
{
    use ResolvesBranchAndTeamAccess;

    public function viewAny(User $user): bool
    {
        return $user->role === Role::SuperAdmin || $user->branch_id !== null;
    }

    public function view(User $user, Customer $customer): bool
    {
        if ($user->role === Role::SuperAdmin) {
            return true;
        }

        if (! $this->hasValidBranchAccess($user, $customer->branch_id)) {
            return false;
        }

        if ($user->role === Role::BranchAdmin) {
            return true;
        }

        if ($user->role === Role::TeamLeader) {
            return $this->customerLinkedToTeamOrUser($customer, $user);
        }

        return $this->customerLinkedToUser($customer, $user);
    }

    public function viewPhone(User $user, Customer $customer): bool
    {
        if ($user->role === Role::SuperAdmin) {
            return true;
        }

        if (! $this->hasValidBranchAccess($user, $customer->branch_id)) {
            return false;
        }

        return match ($user->role) {
            Role::BranchAdmin => true,
            Role::TeamLeader => $this->customerLinkedToTeamOrUser($customer, $user),
            Role::Employee => false,
        };
    }

    private function customerLinkedToUser(Customer $customer, User $user): bool
    {
        return $customer->leads()->where('assigned_to', $user->id)->exists()
            || $customer->calls()->where('employee_id', $user->id)->exists()
            || $customer->followUps()->where('assigned_to', $user->id)->exists();
    }

    private function customerLinkedToTeamOrUser(Customer $customer, User $user): bool
    {
        $teamId = $user->team_id;

        if ($teamId === null) {
            return $this->customerLinkedToUser($customer, $user);
        }

        $matchesOwner = static function (Builder $query) use ($user, $teamId): void {
            $query->where('id', $user->id)->orWhere('team_id', $teamId);
        };

        return $customer->leads()->whereHas('assignedTo', $matchesOwner)->exists()
            || $customer->calls()->whereHas('employee', $matchesOwner)->exists()
            || $customer->followUps()->whereHas('assignedTo', $matchesOwner)->exists();
    }
}
