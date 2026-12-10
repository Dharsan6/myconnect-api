<?php

namespace App\Jobs;

use App\Contracts\PlivoClient;
use App\Enums\CallInitiationState;
use App\Enums\CallStatus;
use App\Events\CallUpdated;
use App\Exceptions\PlivoAmbiguousFailureException;
use App\Exceptions\PlivoDefinitiveFailureException;
use App\Models\Call;
use App\Models\Scopes\BranchScope;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Dispatches outbound call initiation to Plivo without holding database locks during HTTP I/O.
 *
 * Uses short separate transactions:
 * 1. Atomic claim (`pending` -> `claiming`) under row lock, committed immediately.
 * 2. Provider HTTP call outside any database transaction or row lock.
 * 3. Persist provider outcome (`initiated`, `failed`, or `ambiguous`) under a second short lock.
 *
 * `$tries = 1` prevents Laravel's queue worker from blindly re-dialing after an ambiguous failure.
 */
class StartPlivoCall implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(
        public readonly int $callId,
    ) {}

    public function handle(PlivoClient $plivoClient): void
    {
        // Step 1: Atomically claim initiation in a short transaction and commit BEFORE HTTP I/O
        $claimed = BranchScope::withoutBranchScope(function (): ?array {
            return DB::transaction(function (): ?array {
                /** @var Call|null $call */
                $call = Call::query()
                    ->with('employee:id,registered_phone')
                    ->whereKey($this->callId)
                    ->lockForUpdate()
                    ->first();

                if ($call === null) {
                    return null;
                }

                // Idempotency guard: only initiate once while Reserved & Pending without prior IDs
                if (
                    $call->status !== CallStatus::Reserved
                    || $call->initiation_state !== CallInitiationState::Pending
                    || $call->provider_request_uuid !== null
                    || $call->employee_leg_uuid !== null
                ) {
                    return null;
                }

                $employeePhone = $call->employee?->registered_phone;
                $customerPhone = $call->counterparty_phone;

                if ($employeePhone === null || $employeePhone === '' || $customerPhone === null || $customerPhone === '') {
                    $call->forceFill([
                        'initiation_state' => CallInitiationState::Failed,
                        'initiation_error_code' => 'missing_phone_party',
                        'status' => CallStatus::Failed,
                        'ended_at' => CarbonImmutable::now('UTC'),
                        'disposition_required' => false,
                    ])->save();

                    return null;
                }

                $call->forceFill([
                    'initiation_state' => CallInitiationState::Claiming,
                    'initiation_claimed_at' => CarbonImmutable::now('UTC'),
                    'initiation_attempts' => $call->initiation_attempts + 1,
                ])->save();

                return [
                    'call' => $call,
                    'employee_phone' => $employeePhone,
                    'customer_phone' => $customerPhone,
                ];
            });
        });

        if ($claimed === null) {
            return;
        }

        // Step 2: Execute external provider HTTP request OUTSIDE all database locks/transactions
        $providerRequestUuid = null;
        $definitiveErrorCode = null;
        $ambiguousErrorCode = null;

        try {
            $providerRequestUuid = $plivoClient->initiateOutboundCall(
                $claimed['call'],
                $claimed['employee_phone'],
                $claimed['customer_phone'],
            );
        } catch (PlivoDefinitiveFailureException $e) {
            $definitiveErrorCode = substr($e->errorCode, 0, 64);
        } catch (PlivoAmbiguousFailureException $e) {
            $ambiguousErrorCode = substr($e->errorCode, 0, 64);
        } catch (\Throwable) {
            // Unknown unexpected failure after claiming must be treated as ambiguous to prevent double dialing
            $ambiguousErrorCode = 'unexpected_initiation_error';
        }

        // Step 3: Persist provider outcome in a short separate transaction
        $updatedCall = BranchScope::withoutBranchScope(function () use (
            $providerRequestUuid,
            $definitiveErrorCode,
            $ambiguousErrorCode,
        ): ?Call {
            return DB::transaction(function () use (
                $providerRequestUuid,
                $definitiveErrorCode,
                $ambiguousErrorCode,
            ): ?Call {
                /** @var Call|null $call */
                $call = Call::query()
                    ->whereKey($this->callId)
                    ->lockForUpdate()
                    ->first();

                if ($call === null) {
                    return null;
                }

                if ($definitiveErrorCode !== null) {
                    $attributes = [
                        'initiation_state' => CallInitiationState::Failed,
                        'initiation_error_code' => $definitiveErrorCode,
                    ];

                    // Only fail if an early webhook hasn't already proven provider acceptance
                    if ($call->status === CallStatus::Reserved && $call->employee_leg_uuid === null && $call->provider_request_uuid === null) {
                        $attributes['status'] = CallStatus::Failed;
                        $attributes['ended_at'] = CarbonImmutable::now('UTC');
                        $attributes['disposition_required'] = false;
                    }

                    $call->forceFill($attributes)->save();

                    return $call;
                }

                if ($ambiguousErrorCode !== null) {
                    // If an early webhook already reached us while HTTP timed out, accept initiation!
                    if ($call->employee_leg_uuid !== null || $call->provider_request_uuid !== null || $call->status !== CallStatus::Reserved) {
                        $call->forceFill([
                            'initiation_state' => CallInitiationState::Initiated,
                            'initiation_error_code' => null,
                        ])->save();

                        return $call;
                    }

                    // Preserve Reserved / non-failed call state so incoming late webhooks can correlate,
                    // while flagging Ambiguous so no automatic worker retry can issue a duplicate call.
                    $call->forceFill([
                        'initiation_state' => CallInitiationState::Ambiguous,
                        'initiation_error_code' => $ambiguousErrorCode,
                    ])->save();

                    return $call;
                }

                $attributes = [
                    'initiation_state' => CallInitiationState::Initiated,
                    'initiation_error_code' => null,
                ];

                if ($providerRequestUuid !== null && $providerRequestUuid !== '') {
                    if ($call->provider_request_uuid === null) {
                        $attributes['provider_request_uuid'] = $providerRequestUuid;
                    }

                    // Transition Reserved -> Connecting unless an early webhook already advanced the call
                    if ($call->status === CallStatus::Reserved) {
                        $attributes['status'] = CallStatus::Connecting;
                    }
                }

                $call->forceFill($attributes)->save();

                return $call;
            });
        });

        if ($updatedCall !== null) {
            CallUpdated::dispatch($updatedCall);
        }
    }

    public function failed(Throwable $exception): void
    {
        Log::error('StartPlivoCall job failed', [
            'job' => 'StartPlivoCall',
            'call_id' => $this->callId,
            'error_class' => $exception::class,
        ]);
    }
}
