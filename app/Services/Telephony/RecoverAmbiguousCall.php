<?php

namespace App\Services\Telephony;

use App\Enums\CallInitiationState;
use App\Enums\CallStatus;
use App\Events\CallUpdated;
use App\Exceptions\PlivoAmbiguousFailureException;
use App\Models\Call;
use App\Models\Scopes\BranchScope;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Controlled reconciliation for calls stuck in `claiming` or `ambiguous` initiation states.
 *
 * Refuses to release an employee merely because a timeout elapsed: requires either verified
 * terminal provider evidence (`LivePlivoClient::fetchKnownLegTerminalStatus`) or explicit
 * operator confirmation that Plivo Console shows no queued/active call.
 */
class RecoverAmbiguousCall
{
    public function __construct(
        private readonly LivePlivoClient $plivoClient,
    ) {}

    /**
     * @throws PlivoAmbiguousFailureException
     */
    public function recover(
        Call $call,
        bool $operatorConfirmedNoActiveCall = false,
        string $reason = 'controlled_reconciliation',
    ): ?Call {
        $verifiedTerminalState = $this->plivoClient->fetchKnownLegTerminalStatus($call);

        if ($verifiedTerminalState === null && ! $operatorConfirmedNoActiveCall) {
            throw new PlivoAmbiguousFailureException(
                'Cannot release ambiguous call without verified Plivo termination or explicit operator confirmation.',
                'unverified_ambiguous_recovery',
            );
        }

        $updated = BranchScope::withoutBranchScope(function () use (
            $call,
            $verifiedTerminalState,
            $operatorConfirmedNoActiveCall,
            $reason,
        ): ?Call {
            return DB::transaction(function () use (
                $call,
                $verifiedTerminalState,
                $operatorConfirmedNoActiveCall,
                $reason,
            ): ?Call {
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

                // If delayed customer-answer already arrived, honor mandatory disposition and close as Ended
                if ($lockedCall->answered_at !== null) {
                    $lockedCall->forceFill([
                        'initiation_state' => CallInitiationState::Initiated,
                        'status' => CallStatus::Ended,
                        'ended_at' => $lockedCall->ended_at ?? CarbonImmutable::now('UTC'),
                        'b_leg_reconciled_at' => $lockedCall->b_leg_reconciled_at ?? CarbonImmutable::now('UTC'),
                        'disposition_required' => true,
                    ])->save();

                    return $lockedCall;
                }

                $isUnresolved = in_array($lockedCall->initiation_state, [CallInitiationState::Ambiguous, CallInitiationState::Claiming], true)
                    || ($lockedCall->dial_started_at !== null && $lockedCall->b_leg_reconciled_at === null);

                if (! $isUnresolved) {
                    return $lockedCall;
                }

                if ($verifiedTerminalState === null && ! $operatorConfirmedNoActiveCall) {
                    throw new PlivoAmbiguousFailureException(
                        'Cannot release ambiguous call without verified Plivo termination or explicit operator confirmation.',
                        'unverified_ambiguous_recovery',
                    );
                }

                $nowUtc = CarbonImmutable::now('UTC');
                $mappedStatus = match ($verifiedTerminalState) {
                    'busy' => CallStatus::Busy,
                    'no-answer', 'cancel', 'canceled', 'timeout' => CallStatus::Unanswered,
                    default => CallStatus::Failed,
                };

                $lockedCall->forceFill([
                    'initiation_state' => CallInitiationState::Failed,
                    'initiation_error_code' => substr($reason, 0, 64),
                    'status' => $mappedStatus,
                    'ended_at' => $lockedCall->ended_at ?? $nowUtc,
                    'b_leg_reconciled_at' => $nowUtc,
                    'disposition_required' => false,
                ])->save();

                return $lockedCall;
            });
        });

        if ($updated !== null) {
            CallUpdated::dispatch($updated);
        }

        return $updated;
    }
}
