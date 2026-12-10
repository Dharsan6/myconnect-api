<?php

namespace App\Services\Telephony;

use App\Enums\CallInitiationState;
use App\Enums\CallStatus;
use App\Models\Call;
use App\Models\Scopes\BranchScope;

/**
 * Reusable live occupancy and unresolved-telephony checks shared between
 * StartOutboundCall and inbound employee routing.
 *
 * Caller MUST already hold a `lockForUpdate()` on the target `users` row.
 */
class EmployeeCallOccupancy
{
    public function hasActiveCall(int $employeeId): bool
    {
        return Call::query()
            ->withoutGlobalScope(BranchScope::class)
            ->where('employee_id', $employeeId)
            ->whereIn('status', [
                CallStatus::Reserved->value,
                CallStatus::Connecting->value,
                CallStatus::Answered->value,
            ])
            ->lockForUpdate()
            ->exists();
    }

    public function hasUnresolvedTelephonyState(int $employeeId): bool
    {
        return Call::query()
            ->withoutGlobalScope(BranchScope::class)
            ->where('employee_id', $employeeId)
            ->where(function ($query): void {
                $query->whereIn('initiation_state', [
                    CallInitiationState::Claiming->value,
                    CallInitiationState::Ambiguous->value,
                ])->orWhere(function ($q): void {
                    $q->whereNotNull('dial_started_at')
                        ->whereNull('b_leg_reconciled_at');
                });
            })
            ->lockForUpdate()
            ->exists();
    }

    public function isOccupied(int $employeeId): bool
    {
        return $this->hasActiveCall($employeeId) || $this->hasUnresolvedTelephonyState($employeeId);
    }
}
