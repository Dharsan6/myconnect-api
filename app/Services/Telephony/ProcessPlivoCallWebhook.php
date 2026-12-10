<?php

namespace App\Services\Telephony;

use App\Enums\CallDirection;
use App\Enums\CallInitiationState;
use App\Enums\CallStatus;
use App\Enums\FollowUpReason;
use App\Enums\FollowUpStatus;
use App\Events\CallDispositionRequired;
use App\Events\CallUpdated;
use App\Models\Call;
use App\Models\FollowUp;
use App\Models\Interaction;
use App\Models\Scopes\BranchScope;
use App\Models\User;
use App\Models\WebhookEvent;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Applies authenticated Plivo webhook lifecycle transitions deterministically and idempotently.
 *
 * Lock ordering matches StartOutboundCall and SaveCallDisposition:
 * `users` row -> `calls` row -> `webhook_events` processed_at update.
 */
class ProcessPlivoCallWebhook
{
    public function __construct(
        private readonly CreateMissedCallFollowUp $missedCallCreator,
    ) {}

    public function processEvent(int $webhookEventId): void
    {
        /** @var WebhookEvent|null $event */
        $event = WebhookEvent::query()->whereKey($webhookEventId)->first();

        if ($event === null || $event->processed_at !== null) {
            return;
        }

        $payload = is_array($event->payload) ? $event->payload : [];
        $handler = (string) ($payload['handler'] ?? '');

        $outcome = BranchScope::withoutBranchScope(function () use ($event, $payload, $handler): array {
            return DB::transaction(function () use ($event, $payload, $handler): array {
                /** @var WebhookEvent|null $lockedEvent */
                $lockedEvent = WebhookEvent::query()->whereKey($event->id)->lockForUpdate()->first();
                if ($lockedEvent === null || $lockedEvent->processed_at !== null) {
                    return ['call' => null, 'updated' => false, 'disposition_triggered' => false];
                }

                $call = $this->locateCall($payload);
                if ($call === null) {
                    $lockedEvent->forceFill([
                    'processed_at' => CarbonImmutable::now('UTC'),
                    'last_error' => null,
                ])->save();

                    return ['call' => null, 'updated' => false, 'disposition_triggered' => false];
                }

                // Lock employee first, then call (matches StartOutboundCall / SaveCallDisposition)
                User::query()->whereKey($call->employee_id)->lockForUpdate()->first();

                /** @var Call $lockedCall */
                $lockedCall = Call::query()->whereKey($call->id)->lockForUpdate()->firstOrFail();

                // Reject inconsistent RequestUUID / A-leg UUID against already bound call
                if ($this->hasConflictingIdentifiers($lockedCall, $payload)) {
                    $lockedEvent->forceFill([
                    'processed_at' => CarbonImmutable::now('UTC'),
                    'last_error' => null,
                ])->save();

                    return ['call' => $lockedCall, 'updated' => false, 'disposition_triggered' => false];
                }

                $wasDispositionRequired = (bool) $lockedCall->disposition_required;
                $changed = $this->applyTransition($lockedCall, $handler, $payload);

                if ($changed) {
                    $lockedCall->save();
                }

                $lockedEvent->forceFill([
                    'processed_at' => CarbonImmutable::now('UTC'),
                    'last_error' => null,
                ])->save();

                $dispositionTriggered = ! $wasDispositionRequired
                    && $lockedCall->disposition_required
                    && $lockedCall->disposition_saved_at === null;

                return [
                    'call' => $lockedCall->fresh(),
                    'updated' => $changed,
                    'disposition_triggered' => $dispositionTriggered,
                ];
            });
        });

        if ($outcome['call'] !== null && $outcome['updated']) {
            CallUpdated::dispatch($outcome['call']);
        }

        if ($outcome['call'] !== null && $outcome['disposition_triggered']) {
            CallDispositionRequired::dispatch($outcome['call']);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function locateCall(array $payload): ?Call
    {
        $callId = $payload['call_id'] ?? null;
        if (is_numeric($callId) && (int) $callId > 0) {
            $call = Call::query()->whereKey((int) $callId)->first();
            if ($call !== null) {
                return $call;
            }
        }

        $requestUuid = $payload['RequestUUID'] ?? $payload['ALegRequestUUID'] ?? null;
        if (is_string($requestUuid) && $requestUuid !== '') {
            $call = Call::query()->where('provider_request_uuid', $requestUuid)->first();
            if ($call !== null) {
                return $call;
            }
        }

        $aLegUuid = $payload['DialALegUUID'] ?? $payload['ALegUUID'] ?? $payload['CallUUID'] ?? null;
        if (is_string($aLegUuid) && $aLegUuid !== '') {
            $inboundCall = Call::query()->where('provider_inbound_call_uuid', $aLegUuid)->first();
            if ($inboundCall !== null) {
                return $inboundCall;
            }

            $call = Call::query()->where('employee_leg_uuid', $aLegUuid)->first();
            if ($call !== null) {
                return $call;
            }
        }

        $bLegUuid = $payload['DialBLegUUID'] ?? null;
        if (is_string($bLegUuid) && $bLegUuid !== '') {
            $outboundCustomer = Call::query()->where('customer_leg_uuid', $bLegUuid)->first();
            if ($outboundCustomer !== null) {
                return $outboundCustomer;
            }

            return Call::query()->where('employee_leg_uuid', $bLegUuid)->first();
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function hasConflictingIdentifiers(Call $call, array $payload): bool
    {
        if ($call->direction === CallDirection::Inbound) {
            $aLegUuid = $payload['DialALegUUID'] ?? $payload['ALegUUID'] ?? $payload['CallUUID'] ?? null;
            if (
                is_string($aLegUuid)
                && $aLegUuid !== ''
                && $call->provider_inbound_call_uuid !== null
                && ! hash_equals($call->provider_inbound_call_uuid, $aLegUuid)
            ) {
                return true;
            }

            $bLegUuid = $payload['DialBLegUUID'] ?? null;
            if (
                is_string($bLegUuid)
                && $bLegUuid !== ''
                && $call->employee_leg_uuid !== null
                && ! hash_equals($call->employee_leg_uuid, $bLegUuid)
            ) {
                return true;
            }

            return false;
        }

        $requestUuid = $payload['RequestUUID'] ?? $payload['ALegRequestUUID'] ?? null;
        if (
            is_string($requestUuid)
            && $requestUuid !== ''
            && $call->provider_request_uuid !== null
            && ! hash_equals($call->provider_request_uuid, $requestUuid)
        ) {
            return true;
        }

        $aLegUuid = $payload['DialALegUUID'] ?? $payload['ALegUUID'] ?? $payload['CallUUID'] ?? null;
        if (
            is_string($aLegUuid)
            && $aLegUuid !== ''
            && $call->employee_leg_uuid !== null
            && ! hash_equals($call->employee_leg_uuid, $aLegUuid)
        ) {
            return true;
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function applyTransition(Call $call, string $handler, array $payload): bool
    {
        $nowUtc = CarbonImmutable::now('UTC');
        $changed = false;

        if ($call->direction === CallDirection::Inbound) {
            $aLegUuid = $this->nonEmptyString($payload['DialALegUUID'] ?? $payload['ALegUUID'] ?? $payload['CallUUID'] ?? null);
            if ($aLegUuid !== null && $call->customer_leg_uuid === null) {
                $call->customer_leg_uuid = $aLegUuid;
                $changed = true;
            }

            $bLegUuid = $this->nonEmptyString($payload['DialBLegUUID'] ?? null);
            if ($bLegUuid !== null && $call->employee_leg_uuid === null) {
                $call->employee_leg_uuid = $bLegUuid;
                $changed = true;
            }

            return match ($handler) {
                'inbound-dial-callback' => $this->applyInboundDialCallback($call, $payload, $nowUtc) || $changed,
                'inbound-dial-result' => $this->applyInboundDialResult($call, $payload, $nowUtc) || $changed,
                'inbound-hangup' => $this->applyInboundHangup($call, $payload, $nowUtc) || $changed,
                default => $changed,
            };
        }

        $requestUuid = $this->nonEmptyString($payload['RequestUUID'] ?? $payload['ALegRequestUUID'] ?? null);
        if ($requestUuid !== null && $call->provider_request_uuid === null) {
            $call->provider_request_uuid = $requestUuid;
            $changed = true;
        }

        $aLegUuid = $this->nonEmptyString($payload['DialALegUUID'] ?? $payload['ALegUUID'] ?? $payload['CallUUID'] ?? null);
        if ($aLegUuid !== null && $call->employee_leg_uuid === null) {
            $call->employee_leg_uuid = $aLegUuid;
            $changed = true;
        }

        $bLegUuid = $this->nonEmptyString($payload['DialBLegUUID'] ?? null);
        if ($bLegUuid !== null && $call->customer_leg_uuid === null) {
            $call->customer_leg_uuid = $bLegUuid;
            $changed = true;
        }

        // Any authentic provider webhook confirms provider acceptance for ambiguous/claiming calls
        if (in_array($call->initiation_state, [CallInitiationState::Pending, CallInitiationState::Claiming, CallInitiationState::Ambiguous], true)) {
            $call->initiation_state = CallInitiationState::Initiated;
            $call->initiation_error_code = null;
            $changed = true;
        }

        return match ($handler) {
            'ring' => $this->applyEmployeeRing($call) || $changed,
            'hangup' => $this->applyEmployeeHangup($call, $payload, $nowUtc) || $changed,
            'dial-callback' => $this->applyDialCallback($call, $payload, $nowUtc) || $changed,
            'dial-action' => $this->applyDialAction($call, $payload, $nowUtc) || $changed,
            default => $changed,
        };
    }

    private function applyEmployeeRing(Call $call): bool
    {
        if ($call->status === CallStatus::Reserved) {
            $call->status = CallStatus::Connecting;

            return true;
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function applyEmployeeHangup(Call $call, array $payload, CarbonImmutable $nowUtc): bool
    {
        $changed = false;
        $rawStatus = strtolower((string) ($payload['CallStatus'] ?? 'completed'));
        $payloadDuration = $this->nonNegativeInt($payload['BillDuration'] ?? $payload['Duration'] ?? null);
        $endedAt = $this->parseTimestamp($payload['EndTime'] ?? null) ?? $nowUtc;

        // Connected customer call ended on A-leg hangup
        if ($call->answered_at !== null) {
            if ($call->status !== CallStatus::Ended) {
                $call->status = CallStatus::Ended;
                $changed = true;
            }
            if ($call->ended_at === null) {
                $call->ended_at = $endedAt;
                $changed = true;
            }
            if ($call->duration_seconds === null) {
                $computed = $payloadDuration ?? max(0, (int) $call->answered_at->diffInSeconds($call->ended_at));
                $call->duration_seconds = $computed;
                $changed = true;
            }
            if (! $call->disposition_required) {
                $call->disposition_required = true;
                $changed = true;
            }

            return $changed;
        }

        // Never regress already-terminal status
        if ($this->isTerminal($call->status)) {
            return false;
        }

        // Note: A-leg CallStatus='completed' without customer answer means employee answered and hung up
        // before the customer picked up -> map to Unanswered with disposition_required = false.
        $terminal = match ($rawStatus) {
            'busy' => CallStatus::Busy,
            'failed' => CallStatus::Failed,
            default => CallStatus::Unanswered,
        };

        $call->status = $terminal;
        $call->ended_at ??= $endedAt;
        $call->disposition_required = false;

        // If <Dial> was never issued on this call (e.g. A-leg busy/unanswered), B-leg needs no reconciliation.
        // Otherwise leave b_leg_reconciled_at null until dial-callback(hangup) or dial-action confirms B-leg outcome.
        if ($call->dial_started_at === null && $call->b_leg_reconciled_at === null) {
            $call->b_leg_reconciled_at = $endedAt;
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function applyDialCallback(Call $call, array $payload, CarbonImmutable $nowUtc): bool
    {
        $dialAction = strtolower((string) ($payload['DialAction'] ?? $payload['Event'] ?? ''));
        $bLegStatus = strtolower((string) ($payload['DialBLegStatus'] ?? ''));
        $bLegUuid = $this->nonEmptyString($payload['DialBLegUUID'] ?? null);
        $bLegDuration = $this->nonNegativeInt($payload['DialBLegDuration'] ?? $payload['DialBLegBillDuration'] ?? null);

        // Customer leg ringing -> Connecting (only from Reserved)
        if ($dialAction === 'ring' || $dialAction === 'dialring' || $bLegStatus === 'ringing') {
            return $this->applyEmployeeRing($call);
        }

        // Customer leg answers!
        if (
            $dialAction === 'answer'
            || $dialAction === 'connected'
            || $dialAction === 'dialanswer'
            || ($bLegStatus === 'in-progress' && $bLegUuid !== null)
        ) {
            $changed = $this->recordCustomerAnswered($call, $this->parseTimestamp($payload['AnswerTime'] ?? null) ?? $nowUtc);
            if ($call->b_leg_reconciled_at === null) {
                $call->b_leg_reconciled_at = $nowUtc;
                $changed = true;
            }

            return $changed;
        }

        // Customer leg hangup event
        if ($dialAction === 'hangup' || $dialAction === 'dialhangup') {
            $endedAt = $this->parseTimestamp($payload['EndTime'] ?? null) ?? $nowUtc;

            $customerAnswered = $call->answered_at !== null
                || ($bLegStatus === 'completed' && ($bLegUuid !== null || $call->customer_leg_uuid !== null))
                || ($bLegDuration !== null && $bLegDuration > 0);

            if ($customerAnswered) {
                $changed = $this->recordCustomerAnswered(
                    $call,
                    $bLegDuration !== null ? $endedAt->subSeconds($bLegDuration) : $endedAt,
                );

                if ($call->status !== CallStatus::Ended) {
                    $call->status = CallStatus::Ended;
                    $changed = true;
                }
                if ($call->ended_at === null) {
                    $call->ended_at = $endedAt;
                    $changed = true;
                }
                if ($call->b_leg_reconciled_at === null) {
                    $call->b_leg_reconciled_at = $endedAt;
                    $changed = true;
                }
                if ($bLegDuration !== null && ($call->duration_seconds === null || $call->duration_seconds !== $bLegDuration)) {
                    $call->duration_seconds = $bLegDuration;
                    $changed = true;
                } elseif ($call->duration_seconds === null && $call->answered_at !== null) {
                    $call->duration_seconds = max(0, (int) $call->answered_at->diffInSeconds($call->ended_at));
                    $changed = true;
                }

                return $changed;
            }

            if ($this->isTerminal($call->status)) {
                if ($call->b_leg_reconciled_at === null) {
                    $call->b_leg_reconciled_at = $endedAt;

                    return true;
                }

                return false;
            }

            $call->status = match ($bLegStatus) {
                'busy' => CallStatus::Busy,
                'failed' => CallStatus::Failed,
                default => CallStatus::Unanswered,
            };
            $call->ended_at ??= $endedAt;
            $call->b_leg_reconciled_at ??= $endedAt;
            $call->disposition_required = false;

            return true;
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function applyDialAction(Call $call, array $payload, CarbonImmutable $nowUtc): bool
    {
        $dialStatus = strtolower((string) ($payload['DialStatus'] ?? ''));
        $bLegUuid = $this->nonEmptyString($payload['DialBLegUUID'] ?? null);
        $bLegDuration = $this->nonNegativeInt($payload['DialBLegDuration'] ?? $payload['DialBLegBillDuration'] ?? null);
        $endedAt = $this->parseTimestamp($payload['EndTime'] ?? null) ?? $nowUtc;

        $customerAnswered = $call->answered_at !== null
            || ($dialStatus === 'completed' && ($bLegUuid !== null || $call->customer_leg_uuid !== null || ($bLegDuration ?? 0) > 0));

        if ($customerAnswered) {
            $changed = $this->recordCustomerAnswered(
                $call,
                $bLegDuration !== null ? $endedAt->subSeconds($bLegDuration) : $endedAt,
            );

            if ($call->status !== CallStatus::Ended) {
                $call->status = CallStatus::Ended;
                $changed = true;
            }
            if ($call->ended_at === null) {
                $call->ended_at = $endedAt;
                $changed = true;
            }
            if ($call->b_leg_reconciled_at === null) {
                $call->b_leg_reconciled_at = $endedAt;
                $changed = true;
            }
            if ($bLegDuration !== null && $call->duration_seconds === null) {
                $call->duration_seconds = $bLegDuration;
                $changed = true;
            } elseif ($call->duration_seconds === null && $call->answered_at !== null) {
                $call->duration_seconds = max(0, (int) $call->answered_at->diffInSeconds($call->ended_at));
                $changed = true;
            }

            return $changed;
        }

        if ($this->isTerminal($call->status)) {
            if ($call->b_leg_reconciled_at === null) {
                $call->b_leg_reconciled_at = $endedAt;

                return true;
            }

            return false;
        }

        if (in_array($dialStatus, ['busy', 'no-answer', 'timeout', 'cancel', 'failed', 'completed'], true)) {
            $call->status = match ($dialStatus) {
                'busy' => CallStatus::Busy,
                'failed' => CallStatus::Failed,
                default => CallStatus::Unanswered,
            };
            $call->ended_at ??= $endedAt;
            $call->b_leg_reconciled_at ??= $endedAt;
            $call->disposition_required = false;

            return true;
        }

        return false;
    }

    /**
     * Record customer answer while preventing terminal status regression on late-arriving evidence.
     */
    private function recordCustomerAnswered(Call $call, CarbonImmutable $answeredAt): bool
    {
        $changed = false;

        if ($call->answered_at === null) {
            $call->answered_at = $answeredAt;
            $changed = true;
        }

        if (! $call->disposition_required) {
            $call->disposition_required = true;
            $changed = true;
        }

        if (in_array($call->status, [CallStatus::Reserved, CallStatus::Connecting], true)) {
            $call->status = CallStatus::Answered;
            $changed = true;
        } elseif (in_array($call->status, [CallStatus::Unanswered, CallStatus::Failed], true)) {
            // Delayed customer-answer evidence arrived after premature terminal status:
            // preserve terminal lifecycle cleanly by moving to Ended (never Connecting/Answered).
            $call->status = CallStatus::Ended;
            $call->ended_at ??= $answeredAt;
            $changed = true;
        }

        return $changed;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function applyInboundDialCallback(Call $call, array $payload, CarbonImmutable $nowUtc): bool
    {
        $dialAction = strtolower((string) ($payload['DialAction'] ?? $payload['Event'] ?? ''));
        $bLegStatus = strtolower((string) ($payload['DialBLegStatus'] ?? ''));
        $bLegUuid = $this->nonEmptyString($payload['DialBLegUUID'] ?? null);
        $bLegDuration = $this->nonNegativeInt($payload['DialBLegDuration'] ?? $payload['DialBLegBillDuration'] ?? null);

        if ($dialAction === 'ring' || $dialAction === 'dialring' || $bLegStatus === 'ringing') {
            return $this->applyEmployeeRing($call);
        }

        // For inbound calls, B-leg answer/connected means the routed employee answered the caller!
        if (
            $dialAction === 'answer'
            || $dialAction === 'connected'
            || $dialAction === 'dialanswer'
            || ($bLegStatus === 'in-progress' && $bLegUuid !== null)
        ) {
            $changed = $this->recordCustomerAnswered($call, $this->parseTimestamp($payload['AnswerTime'] ?? null) ?? $nowUtc);
            $this->reconcilePrematureMissedCallFollowUp($call);
            if ($call->b_leg_reconciled_at === null) {
                $call->b_leg_reconciled_at = $nowUtc;
                $changed = true;
            }

            return $changed;
        }

        if ($dialAction === 'hangup' || $dialAction === 'dialhangup') {
            $endedAt = $this->parseTimestamp($payload['EndTime'] ?? null) ?? $nowUtc;

            $employeeAnswered = $call->answered_at !== null
                || ($bLegStatus === 'completed' && ($bLegUuid !== null || $call->employee_leg_uuid !== null))
                || ($bLegDuration !== null && $bLegDuration > 0);

            if ($employeeAnswered) {
                $changed = $this->recordCustomerAnswered(
                    $call,
                    $bLegDuration !== null ? $endedAt->subSeconds($bLegDuration) : $endedAt,
                );
                $this->reconcilePrematureMissedCallFollowUp($call);

                if ($call->status !== CallStatus::Ended) {
                    $call->status = CallStatus::Ended;
                    $changed = true;
                }
                if ($call->ended_at === null) {
                    $call->ended_at = $endedAt;
                    $changed = true;
                }
                if ($call->b_leg_reconciled_at === null) {
                    $call->b_leg_reconciled_at = $endedAt;
                    $changed = true;
                }
                if ($bLegDuration !== null && ($call->duration_seconds === null || $call->duration_seconds !== $bLegDuration)) {
                    $call->duration_seconds = $bLegDuration;
                    $changed = true;
                } elseif ($call->duration_seconds === null && $call->answered_at !== null) {
                    $call->duration_seconds = max(0, (int) $call->answered_at->diffInSeconds($call->ended_at));
                    $changed = true;
                }

                return $changed;
            }

            if ($this->isTerminal($call->status)) {
                $changed = false;
                if ($call->b_leg_reconciled_at === null) {
                    $call->b_leg_reconciled_at = $endedAt;
                    $changed = true;
                }
                $this->missedCallCreator->execute($call);

                return $changed;
            }

            $terminal = match ($bLegStatus) {
                'busy' => CallStatus::Busy,
                'failed' => CallStatus::Failed,
                default => CallStatus::Unanswered,
            };

            $call->status = $terminal;
            $call->ended_at ??= $endedAt;
            $call->b_leg_reconciled_at ??= $endedAt;
            $call->disposition_required = false;
            $call->save();

            $this->missedCallCreator->execute($call, $terminal);

            return true;
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function applyInboundDialResult(Call $call, array $payload, CarbonImmutable $nowUtc): bool
    {
        $dialStatus = strtolower((string) ($payload['DialStatus'] ?? ''));
        $bLegUuid = $this->nonEmptyString($payload['DialBLegUUID'] ?? null);
        $bLegDuration = $this->nonNegativeInt($payload['DialBLegDuration'] ?? $payload['DialBLegBillDuration'] ?? null);
        $endedAt = $this->parseTimestamp($payload['EndTime'] ?? null) ?? $nowUtc;

        $employeeAnswered = $call->answered_at !== null
            || ($dialStatus === 'completed' && ($bLegUuid !== null || $call->employee_leg_uuid !== null || ($bLegDuration ?? 0) > 0));

        if ($employeeAnswered) {
            $changed = $this->recordCustomerAnswered(
                $call,
                $bLegDuration !== null ? $endedAt->subSeconds($bLegDuration) : $endedAt,
            );
            $this->reconcilePrematureMissedCallFollowUp($call);

            if ($call->status !== CallStatus::Ended) {
                $call->status = CallStatus::Ended;
                $changed = true;
            }
            if ($call->ended_at === null) {
                $call->ended_at = $endedAt;
                $changed = true;
            }
            if ($call->b_leg_reconciled_at === null) {
                $call->b_leg_reconciled_at = $endedAt;
                $changed = true;
            }
            if ($bLegDuration !== null && $call->duration_seconds === null) {
                $call->duration_seconds = $bLegDuration;
                $changed = true;
            } elseif ($call->duration_seconds === null && $call->answered_at !== null) {
                $call->duration_seconds = max(0, (int) $call->answered_at->diffInSeconds($call->ended_at));
                $changed = true;
            }

            return $changed;
        }

        if ($this->isTerminal($call->status)) {
            $changed = false;
            if ($call->b_leg_reconciled_at === null) {
                $call->b_leg_reconciled_at = $endedAt;
                $changed = true;
            }
            $this->missedCallCreator->execute($call);

            return $changed;
        }

        $terminal = match ($dialStatus) {
            'busy' => CallStatus::Busy,
            'failed' => CallStatus::Failed,
            default => CallStatus::Unanswered,
        };

        $call->status = $terminal;
        $call->ended_at ??= $endedAt;
        $call->b_leg_reconciled_at ??= $endedAt;
        $call->disposition_required = false;
        $call->save();

        $this->missedCallCreator->execute($call, $terminal);

        return true;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function applyInboundHangup(Call $call, array $payload, CarbonImmutable $nowUtc): bool
    {
        $rawStatus = strtolower((string) ($payload['CallStatus'] ?? 'completed'));
        $payloadDuration = $this->nonNegativeInt($payload['BillDuration'] ?? $payload['Duration'] ?? null);
        $endedAt = $this->parseTimestamp($payload['EndTime'] ?? null) ?? $nowUtc;

        if ($call->answered_at !== null) {
            $changed = false;
            if ($call->status !== CallStatus::Ended) {
                $call->status = CallStatus::Ended;
                $changed = true;
            }
            if ($call->ended_at === null) {
                $call->ended_at = $endedAt;
                $changed = true;
            }
            if ($call->duration_seconds === null) {
                $call->duration_seconds = $payloadDuration ?? max(0, (int) $call->answered_at->diffInSeconds($call->ended_at));
                $changed = true;
            }
            if (! $call->disposition_required) {
                $call->disposition_required = true;
                $changed = true;
            }

            return $changed;
        }

        if ($this->isTerminal($call->status)) {
            return false;
        }

        $terminal = match ($rawStatus) {
            'busy' => CallStatus::Busy,
            'failed' => CallStatus::Failed,
            default => CallStatus::Unanswered,
        };

        $call->status = $terminal;
        $call->ended_at ??= $endedAt;
        $call->disposition_required = false;

        // If caller hung up during IVR before any employee dial was started, finalize missed callback immediately.
        if ($call->dial_started_at === null) {
            $call->b_leg_reconciled_at ??= $endedAt;
            $call->save();
            $this->missedCallCreator->execute($call, $terminal, 'Caller hung up during IVR before reaching an employee.');
        }

        return true;
    }

    /**
     * If delayed authoritative answer evidence arrives after premature missed-call processing,
     * remove any un-worked missed-call follow-up so a connected call never keeps an inconsistent callback task.
     */
    private function reconcilePrematureMissedCallFollowUp(Call $call): void
    {
        $followUp = FollowUp::query()
            ->where('source_call_id', $call->id)
            ->where('reason', FollowUpReason::MissedCall->value)
            ->lockForUpdate()
            ->first();

        if ($followUp === null) {
            return;
        }

        $hasInteractionHistory = Interaction::query()
            ->where('follow_up_id', $followUp->id)
            ->exists();

        if ($followUp->status === FollowUpStatus::Scheduled && ! $hasInteractionHistory) {
            $followUp->delete();
            $call->missed_call_processed_at = null;
        }
    }

    private function isTerminal(CallStatus $status): bool
    {
        return in_array($status, [
            CallStatus::Ended,
            CallStatus::Busy,
            CallStatus::Unanswered,
            CallStatus::Failed,
        ], true);
    }

    private function nonEmptyString(mixed $value): ?string
    {
        if (! is_string($value) && ! is_numeric($value)) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed !== '' ? $trimmed : null;
    }

    private function nonNegativeInt(mixed $value): ?int
    {
        if ($value === null || $value === '' || ! is_numeric($value)) {
            return null;
        }

        return max(0, (int) $value);
    }

    private function parseTimestamp(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value, 'UTC')->utc();
        } catch (\Throwable) {
            return null;
        }
    }
}
