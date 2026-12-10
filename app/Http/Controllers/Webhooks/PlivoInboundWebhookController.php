<?php

namespace App\Http\Controllers\Webhooks;

use App\Enums\Availability;
use App\Enums\CallDirection;
use App\Enums\CallInitiationState;
use App\Enums\CallStatus;
use App\Events\CallUpdated;
use App\Events\InboundCallReceived;
use App\Http\Controllers\Controller;
use App\Models\Call;
use App\Models\Scopes\BranchScope;
use App\Models\User;
use App\Services\Telephony\CreateMissedCallFollowUp;
use App\Services\Telephony\EmployeeCallOccupancy;
use App\Services\Telephony\MatchInboundCustomer;
use App\Services\Telephony\PlivoWebhookPayloadSanitizer;
use App\Services\Telephony\PlivoXmlBuilder;
use App\Services\Telephony\ProcessPlivoCallWebhook;
use App\Services\Telephony\WebhookEventDispatcher;
use App\Support\PhoneNormalizer;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * Handles Plivo V3-signed inbound IVR, extension routing, and missed-call webhooks.
 */
class PlivoInboundWebhookController extends Controller
{
    public function __construct(
        private readonly PlivoWebhookPayloadSanitizer $sanitizer,
        private readonly PlivoXmlBuilder $xmlBuilder,
        private readonly ProcessPlivoCallWebhook $processor,
        private readonly EmployeeCallOccupancy $occupancy,
        private readonly MatchInboundCustomer $customerMatcher,
        private readonly CreateMissedCallFollowUp $missedCallCreator,
        private readonly WebhookEventDispatcher $dispatcher,
    ) {}

    public function answer(Request $request): Response
    {
        if (
            $request->has('destination')
            || $request->has('registered_phone')
            || $request->has('employee_id')
            || $request->has('branch_id')
        ) {
            return $this->xml($this->xmlBuilder->hangup(), 403);
        }

        $configuredInbound = PhoneNormalizer::normalize(config('services.plivo.inbound_number'));
        if ($configuredInbound === null) {
            return $this->xml($this->xmlBuilder->hangup(), 500);
        }

        $toNumber = PhoneNormalizer::normalize((string) $request->input('To', ''));
        if ($toNumber === null || ! hash_equals($configuredInbound, $toNumber)) {
            return $this->xml($this->xmlBuilder->hangup(), 403);
        }

        $callerPhone = PhoneNormalizer::normalize((string) $request->input('From', ''));
        if ($callerPhone === null) {
            return $this->xml($this->xmlBuilder->hangup(), 422);
        }

        $callUuid = trim((string) $request->input('CallUUID', ''));
        if ($callUuid === '') {
            return $this->xml($this->xmlBuilder->hangup(), 422);
        }

        $sanitized = $this->sanitizer->sanitize($request, 'inbound-answer');
        $uniqueKey = $this->sanitizer->uniqueKey('inbound-answer', $sanitized);

        $outcome = BranchScope::withoutBranchScope(function () use ($callUuid, $callerPhone, $sanitized, $uniqueKey): array {
            return DB::transaction(function () use ($callUuid, $callerPhone, $sanitized, $uniqueKey): array {
                // Read without FOR UPDATE first so concurrent answer webhooks never deadlock on gap locks
                $existing = Call::query()
                    ->where('provider_inbound_call_uuid', $callUuid)
                    ->first();

                $created = false;
                if ($existing === null) {
                    try {
                        $existing = Call::query()->create([
                            'branch_id' => null,
                            'employee_id' => null,
                            'direction' => CallDirection::Inbound,
                            'status' => CallStatus::Connecting,
                            'provider_inbound_call_uuid' => $callUuid,
                            'customer_leg_uuid' => $callUuid,
                            'counterparty_phone' => $callerPhone,
                            'initiation_state' => CallInitiationState::Initiated,
                            'started_at' => CarbonImmutable::now('UTC'),
                            'disposition_required' => false,
                        ]);
                        $created = true;
                    } catch (UniqueConstraintViolationException) {
                        $existing = Call::query()
                            ->where('provider_inbound_call_uuid', $callUuid)
                            ->lockForUpdate()
                            ->firstOrFail();
                    } catch (QueryException $e) {
                        if ((string) ($e->errorInfo[0] ?? '') !== '23000') {
                            throw $e;
                        }

                        $existing = Call::query()
                            ->where('provider_inbound_call_uuid', $callUuid)
                            ->lockForUpdate()
                            ->firstOrFail();
                    }
                } else {
                    $existing = Call::query()
                        ->whereKey($existing->id)
                        ->lockForUpdate()
                        ->firstOrFail();
                }

                $this->dispatcher->recordSynchronous($uniqueKey, $sanitized);

                // Do not re-prompt IVR if call is already routed or terminated
                if (
                    $existing->employee_id !== null
                    || $existing->dial_started_at !== null
                    || ! in_array($existing->status, [CallStatus::Reserved, CallStatus::Connecting], true)
                ) {
                    return ['action' => 'hangup', 'call' => $existing, 'created' => false];
                }

                return ['action' => 'ivr', 'call' => $existing, 'created' => $created];
            }, attempts: 3);
        });

        if ($outcome['created'] ?? false) {
            CallUpdated::dispatch($outcome['call']);
        }

        if ($outcome['action'] !== 'ivr') {
            return $this->xml($this->xmlBuilder->hangup(), 200);
        }

        $xml = $this->xmlBuilder->inboundIvrPrompt(
            $outcome['call'],
            'Welcome to MY CONNECT. Please enter your employee extension.',
        );

        return $this->xml($xml, 200);
    }

    public function extension(Request $request): Response
    {
        if (
            $request->has('destination')
            || $request->has('registered_phone')
            || $request->has('dial_to')
            || $request->has('employee_id')
            || $request->has('branch_id')
        ) {
            return $this->xml($this->xmlBuilder->hangup(), 403);
        }

        $sanitized = $this->sanitizer->sanitize($request, 'inbound-extension');
        $rawDigits = trim((string) ($request->input('Digits') ?? $request->query('Digits', '')));
        $isTimeout = $request->boolean('ivr_timeout');
        $maxRetries = max(0, (int) config('services.plivo.inbound_ivr_max_retries', 2));
        $dialCallerId = PhoneNormalizer::normalize(
            (string) (config('services.plivo.outbound_number') ?: config('services.plivo.inbound_number'))
        );

        $outcome = BranchScope::withoutBranchScope(function () use (
            $sanitized,
            $rawDigits,
            $isTimeout,
            $maxRetries,
            $dialCallerId,
        ): array {
            return DB::transaction(function () use (
                $sanitized,
                $rawDigits,
                $isTimeout,
                $maxRetries,
                $dialCallerId,
            ): array {
                $call = $this->processor->locateCall($sanitized);
                if ($call === null) {
                    return ['action' => 'not_found', 'call' => null, 'updated' => false, 'inbound_alert' => false];
                }

                if ($call->direction !== CallDirection::Inbound) {
                    return ['action' => 'forbidden', 'call' => null, 'updated' => false, 'inbound_alert' => false];
                }

                if ($this->processor->hasConflictingIdentifiers($call, $sanitized)) {
                    return ['action' => 'forbidden', 'call' => null, 'updated' => false, 'inbound_alert' => false];
                }

                $validDigitsFormat = ! $isTimeout && preg_match('/^\d{1,6}$/', $rawDigits) === 1;
                $candidateUserId = $validDigitsFormat
                    ? User::query()->where('extension', $rawDigits)->value('id')
                    : null;

                // Lock candidate employee BEFORE locking call (consistent users -> calls lock order)
                $employee = $candidateUserId !== null
                    ? User::query()->whereKey($candidateUserId)->lockForUpdate()->first()
                    : null;

                /** @var Call $lockedCall */
                $lockedCall = Call::query()->whereKey($call->id)->lockForUpdate()->firstOrFail();

                if (! in_array($lockedCall->status, [CallStatus::Reserved, CallStatus::Connecting], true)) {
                    return ['action' => 'hangup', 'call' => $lockedCall, 'updated' => false, 'inbound_alert' => false];
                }

                // Check duplicate extension callback on an already-routed call
                if ($lockedCall->employee_id !== null || $lockedCall->dial_started_at !== null) {
                    $hasDialProgression = $lockedCall->employee_leg_uuid !== null
                        || $lockedCall->answered_at !== null
                        || $lockedCall->b_leg_reconciled_at !== null
                        || $lockedCall->ended_at !== null;

                    if (
                        ! $hasDialProgression
                        && $employee !== null
                        && $lockedCall->employee_id === $employee->id
                        && PhoneNormalizer::isValidE164($employee->registered_phone)
                        && $dialCallerId !== null
                    ) {
                        return [
                            'action' => 'dial',
                            'call' => $lockedCall,
                            'employee_phone' => $employee->registered_phone,
                            'dial_caller_id' => $dialCallerId,
                            'updated' => false,
                            'inbound_alert' => false,
                        ];
                    }

                    return ['action' => 'hangup', 'call' => $lockedCall, 'updated' => false, 'inbound_alert' => false];
                }

                // Empty/timeout or invalid/unknown extension -> bounded IVR retry or organization queue callback
                if (! $validDigitsFormat || $employee === null) {
                    $lockedCall->ivr_attempts = (int) $lockedCall->ivr_attempts + 1;

                    if ($lockedCall->ivr_attempts <= $maxRetries) {
                        $lockedCall->save();

                        $eventPayload = array_merge($sanitized, ['attempt' => $lockedCall->ivr_attempts]);
                        $this->dispatcher->recordSynchronous(
                            $this->sanitizer->uniqueKey('inbound-extension', $eventPayload),
                            $eventPayload,
                        );

                        $prompt = $isTimeout || $rawDigits === ''
                            ? 'We did not receive an extension. Please enter your employee extension.'
                            : 'We could not connect to that extension. Please try entering your employee extension again.';

                        return [
                            'action' => 'retry_ivr',
                            'call' => $lockedCall->fresh(),
                            'prompt' => $prompt,
                            'updated' => true,
                            'inbound_alert' => false,
                        ];
                    }

                    $nowUtc = CarbonImmutable::now('UTC');
                    $lockedCall->forceFill([
                        'branch_id' => null,
                        'employee_id' => null,
                        'customer_id' => null,
                        'lead_id' => null,
                        'status' => CallStatus::Unanswered,
                        'ended_at' => $nowUtc,
                        'b_leg_reconciled_at' => $nowUtc,
                        'disposition_required' => false,
                    ])->save();

                    $this->missedCallCreator->execute(
                        $lockedCall,
                        CallStatus::Unanswered,
                        'Inbound caller did not enter a valid employee extension.',
                    );

                    return [
                        'action' => 'missed_close',
                        'call' => $lockedCall->fresh(),
                        'message' => 'No representative is available right now. Your callback request has been recorded. Goodbye.',
                        'updated' => true,
                        'inbound_alert' => false,
                    ];
                }

                // Valid employee matched by unique extension: match customer strictly within employee scope
                $matchedCrm = $lockedCall->counterparty_phone !== null
                    ? $this->customerMatcher->matchForEmployee($employee, $lockedCall->counterparty_phone)
                    : ['customer_id' => null, 'lead_id' => null];

                $nowUtc = CarbonImmutable::now('UTC');
                $isEligible = $employee->is_active
                    && $employee->password !== null
                    && $employee->branch_id !== null
                    && PhoneNormalizer::isValidE164($employee->registered_phone)
                    && $dialCallerId !== null;

                $isAvailable = $employee->availability === Availability::Available;
                $isOccupied = $isEligible && $this->occupancy->isOccupied($employee->id);

                // Route to live ringing ONLY if eligible, available, and not busy/unresolved
                if ($isEligible && $isAvailable && ! $isOccupied) {
                    $lockedCall->forceFill([
                        'branch_id' => $employee->branch_id,
                        'employee_id' => $employee->id,
                        'customer_id' => $matchedCrm['customer_id'],
                        'lead_id' => $matchedCrm['lead_id'],
                        'status' => CallStatus::Connecting,
                        'dial_started_at' => $nowUtc,
                    ])->save();

                    $eventPayload = array_merge($sanitized, ['attempt' => $lockedCall->ivr_attempts]);
                    $this->dispatcher->recordSynchronous(
                        $this->sanitizer->uniqueKey('inbound-extension', $eventPayload),
                        $eventPayload,
                    );

                    return [
                        'action' => 'dial',
                        'call' => $lockedCall->fresh(),
                        'employee_phone' => $employee->registered_phone,
                        'dial_caller_id' => $dialCallerId,
                        'updated' => true,
                        'inbound_alert' => true,
                    ];
                }

                // Available employee is currently occupied on another call -> log Busy & assign missed call to employee
                if ($isEligible && $isAvailable && $isOccupied) {
                    $lockedCall->forceFill([
                        'branch_id' => $employee->branch_id,
                        'employee_id' => $employee->id,
                        'customer_id' => $matchedCrm['customer_id'],
                        'lead_id' => $matchedCrm['lead_id'],
                        'status' => CallStatus::Busy,
                        'ended_at' => $nowUtc,
                        'b_leg_reconciled_at' => $nowUtc,
                        'disposition_required' => false,
                    ])->save();

                    $this->missedCallCreator->execute(
                        $lockedCall,
                        CallStatus::Busy,
                        'Employee was busy on another call when inbound extension was dialed.',
                    );

                    return [
                        'action' => 'missed_close',
                        'call' => $lockedCall->fresh(),
                        'message' => 'The representative is currently on another call. Your callback request has been logged. Goodbye.',
                        'updated' => true,
                        'inbound_alert' => false,
                    ];
                }

                // Employee is unavailable, disabled, or otherwise ineligible -> route to branch queue (or org queue if no branch)
                $lockedCall->forceFill([
                    'branch_id' => $employee->branch_id,
                    'employee_id' => null,
                    'customer_id' => $employee->branch_id !== null ? $matchedCrm['customer_id'] : null,
                    'lead_id' => $employee->branch_id !== null ? $matchedCrm['lead_id'] : null,
                    'status' => CallStatus::Unanswered,
                    'ended_at' => $nowUtc,
                    'b_leg_reconciled_at' => $nowUtc,
                    'disposition_required' => false,
                ])->save();

                $this->missedCallCreator->execute(
                    $lockedCall,
                    CallStatus::Unanswered,
                    'Employee unavailable or ineligible for inbound routing.',
                );

                return [
                    'action' => 'missed_close',
                    'call' => $lockedCall->fresh(),
                    'message' => 'The representative is currently unavailable. Your callback request has been queued. Goodbye.',
                    'updated' => true,
                    'inbound_alert' => false,
                ];
            });
        });

        if ($outcome['call'] !== null && ($outcome['updated'] ?? false)) {
            CallUpdated::dispatch($outcome['call']);
        }

        if ($outcome['call'] !== null && ($outcome['inbound_alert'] ?? false)) {
            InboundCallReceived::dispatch($outcome['call']);
        }

        return match ($outcome['action']) {
            'not_found' => $this->xml($this->xmlBuilder->hangup(), 404),
            'forbidden' => $this->xml($this->xmlBuilder->hangup(), 403),
            'retry_ivr' => $this->xml($this->xmlBuilder->inboundIvrPrompt($outcome['call'], $outcome['prompt']), 200),
            'dial' => $this->xml($this->xmlBuilder->inboundDialEmployee(
                $outcome['call'],
                $outcome['dial_caller_id'],
                $outcome['employee_phone'],
            ), 200),
            'missed_close' => $this->xml($this->xmlBuilder->inboundSpeakAndHangup($outcome['message']), 200),
            default => $this->xml($this->xmlBuilder->hangup(), 200),
        };
    }

    public function dialResult(Request $request): Response
    {
        $this->dispatcher->persistAndQueue($request, 'inbound-dial-result');

        $dialStatus = strtolower((string) $request->input('DialStatus', ''));
        $dialBLegUuid = trim((string) $request->input('DialBLegUUID', ''));

        if ($dialStatus === 'completed' && $dialBLegUuid !== '') {
            return $this->xml($this->xmlBuilder->hangup(), 200);
        }

        return $this->xml(
            $this->xmlBuilder->inboundSpeakAndHangup('No representative answered. Your callback request has been saved. Goodbye.'),
            200,
        );
    }

    public function dialCallback(Request $request): Response
    {
        $this->dispatcher->persistAndQueue($request, 'inbound-dial-callback');

        return response('', 200);
    }

    public function hangup(Request $request): Response
    {
        $this->dispatcher->persistAndQueue($request, 'inbound-hangup');

        return response('', 200);
    }

    private function xml(string $body, int $status): Response
    {
        return response($body, $status, [
            'Content-Type' => 'application/xml; charset=utf-8',
        ]);
    }
}
