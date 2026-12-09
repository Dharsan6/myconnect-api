<?php

namespace App\Services\Telephony;

use App\Enums\CallInitiationState;
use App\Enums\CallStatus;
use App\Events\CallUpdated;
use App\Models\Call;
use App\Models\Scopes\BranchScope;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Controlled recovery for calls stuck in `claiming` or `ambiguous` initiation states
 * (e.g. worker crash or HTTP timeout) without ever placing a duplicate outbound Plivo call.
 */
class RecoverAmbiguousCall
{
    public function recoverAsFailed(Call $call, string $reason = 'controlled_recovery'): ?Call
    {
        $updated = BranchScope::withoutBranchScope(function () use ($call, $reason): ?Call {
            return DB::transaction(function () use ($call, $reason): ?Call {
                /** @var User $employee */
                User::query()
                    ->whereKey($call->employee_id)
                    ->lockForUpdate()
                    ->firstOrFail();

                /** @var Call|null $lockedCall */
                $lockedCall = Call::query()
                    ->whereKey($call->id)
                    ->lockForUpdate()
                    ->first();

                if ($lockedCall === null) {
                    return null;
                }

                if (
                    $lockedCall->status !== CallStatus::Reserved
                    || ! in_array($lockedCall->initiation_state, [CallInitiationState::Ambiguous, CallInitiationState::Claiming], true)
                    || $lockedCall->employee_leg_uuid !== null
                ) {
                    return $lockedCall;
                }

                $lockedCall->forceFill([
                    'initiation_state' => CallInitiationState::Failed,
                    'initiation_error_code' => substr($reason, 0, 64),
                    'status' => CallStatus::Failed,
                    'ended_at' => CarbonImmutable::now('UTC'),
                    'disposition_required' => false,
                ])->save();

                return $lockedCall;
            });
        });

        if ($updated !== null && $updated->status === CallStatus::Failed) {
            CallUpdated::dispatch($updated);
        }

        return $updated;
    }
}
