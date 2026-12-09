<?php

namespace App\Http\Controllers\Webhooks;

use App\Enums\CallDirection;
use App\Enums\CallInitiationState;
use App\Enums\CallStatus;
use App\Events\CallUpdated;
use App\Http\Controllers\Controller;
use App\Jobs\ProcessPlivoWebhookEvent;
use App\Models\Call;
use App\Models\Scopes\BranchScope;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Services\Telephony\PlivoWebhookPayloadSanitizer;
use App\Services\Telephony\PlivoXmlBuilder;
use App\Services\Telephony\ProcessPlivoCallWebhook;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * Handles Plivo V3-signed voice webhooks.
 *
 * - `answer` returns `<Dial>` XML synchronously and idempotently retries `<Dial>` only when
 *   the call is still awaiting initial customer bridging (preventing premature `<Hangup/>`
 *   on lost HTTP responses without ever issuing duplicate dials once B-leg activity exists).
 * - Asynchronous callbacks persist sanitized `WebhookEvent` rows with `last_dispatched_at`
 *   and re-dispatch unprocessed orphaned events if a previous queue dispatch failed.
 */
class PlivoOutboundWebhookController extends Controller
{
    public function __construct(
        private readonly PlivoWebhookPayloadSanitizer $sanitizer,
        private readonly PlivoXmlBuilder $xmlBuilder,
        private readonly ProcessPlivoCallWebhook $processor,
    ) {}

    public function answer(Request $request): Response
    {
        if ($request->has('destination') || $request->has('customer_phone') || $request->has('dial_to')) {
            return response($this->xmlBuilder->hangup(), 403, [
                'Content-Type' => 'application/xml; charset=utf-8',
            ]);
        }

        $outboundNumber = trim((string) config('services.plivo.outbound_number', ''));
        if ($outboundNumber === '') {
            return response($this->xmlBuilder->hangup(), 500, [
                'Content-Type' => 'application/xml; charset=utf-8',
            ]);
        }

        $sanitized = $this->sanitizer->sanitize($request, 'answer');
        $uniqueKey = $this->sanitizer->uniqueKey('answer', $sanitized);
        $aLegUuid = trim((string) ($sanitized['CallUUID'] ?? ''));
        $requestUuid = trim((string) ($sanitized['RequestUUID'] ?? ''));

        $outcome = BranchScope::withoutBranchScope(function () use (
            $sanitized,
            $uniqueKey,
            $aLegUuid,
            $requestUuid,
        ): array {
            return DB::transaction(function () use (
                $sanitized,
                $uniqueKey,
                $aLegUuid,
                $requestUuid,
            ): array {
                $call = $this->processor->locateCall($sanitized);
                if ($call === null) {
                    return ['status' => 'not_found', 'call' => null, 'updated' => false];
                }

                User::query()->whereKey($call->employee_id)->lockForUpdate()->first();

                /** @var Call $lockedCall */
                $lockedCall = Call::query()->whereKey($call->id)->lockForUpdate()->firstOrFail();

                if ($lockedCall->direction !== CallDirection::Outbound) {
                    return ['status' => 'forbidden', 'call' => null, 'updated' => false];
                }

                if ($this->processor->hasConflictingIdentifiers($lockedCall, $sanitized)) {
                    return ['status' => 'forbidden', 'call' => null, 'updated' => false];
                }

                $customerPhone = $lockedCall->counterparty_phone;
                if ($customerPhone === null || trim($customerPhone) === '') {
                    return ['status' => 'invalid', 'call' => null, 'updated' => false];
                }

                if (! in_array($lockedCall->status, [CallStatus::Reserved, CallStatus::Connecting], true)) {
                    return ['status' => 'duplicate_or_closed', 'call' => $lockedCall, 'updated' => false];
                }

                // If B-leg has already started, answered, reconciled, or ended, never issue another Dial
                $hasDialProgression = $lockedCall->customer_leg_uuid !== null
                    || $lockedCall->answered_at !== null
                    || $lockedCall->b_leg_reconciled_at !== null
                    || $lockedCall->ended_at !== null
                    || WebhookEvent::query()
                        ->where('payload->call_id', (string) $lockedCall->id)
                        ->whereIn('payload->handler', ['dial-callback', 'dial-action', 'hangup'])
                        ->exists();

                if ($hasDialProgression) {
                    return ['status' => 'duplicate_or_closed', 'call' => $lockedCall, 'updated' => false];
                }

                if ($aLegUuid === '' && $lockedCall->employee_leg_uuid !== null) {
                    return ['status' => 'duplicate_or_closed', 'call' => $lockedCall, 'updated' => false];
                }

                $existingAnswer = WebhookEvent::query()->where('unique_key', $uniqueKey)->first();
                if ($existingAnswer !== null) {
                    // Legitimate retry after lost HTTP XML response before any B-leg event began:
                    // return the exact deterministic Dial XML without creating duplicate records.
                    if ($lockedCall->dial_started_at !== null) {
                        return [
                            'status' => 'dial',
                            'call' => $lockedCall,
                            'customer_phone' => $customerPhone,
                            'updated' => false,
                        ];
                    }

                    return ['status' => 'duplicate_or_closed', 'call' => $lockedCall, 'updated' => false];
                }

                try {
                    WebhookEvent::query()->create([
                        'provider' => 'plivo',
                        'unique_key' => $uniqueKey,
                        'payload' => $sanitized,
                        'processed_at' => CarbonImmutable::now('UTC'),
                        'last_dispatched_at' => CarbonImmutable::now('UTC'),
                    ]);
                } catch (UniqueConstraintViolationException|QueryException) {
                    if ($lockedCall->dial_started_at !== null) {
                        return [
                            'status' => 'dial',
                            'call' => $lockedCall,
                            'customer_phone' => $customerPhone,
                            'updated' => false,
                        ];
                    }

                    return ['status' => 'duplicate_or_closed', 'call' => $lockedCall, 'updated' => false];
                }

                $nowUtc = CarbonImmutable::now('UTC');
                $changed = false;

                if ($requestUuid !== '' && $lockedCall->provider_request_uuid === null) {
                    $lockedCall->provider_request_uuid = $requestUuid;
                    $changed = true;
                }
                if ($aLegUuid !== '' && $lockedCall->employee_leg_uuid === null) {
                    $lockedCall->employee_leg_uuid = $aLegUuid;
                    $changed = true;
                }
                if ($lockedCall->dial_started_at === null) {
                    $lockedCall->dial_started_at = $nowUtc;
                    $changed = true;
                }
                if (in_array($lockedCall->initiation_state, [CallInitiationState::Pending, CallInitiationState::Claiming, CallInitiationState::Ambiguous], true)) {
                    $lockedCall->initiation_state = CallInitiationState::Initiated;
                    $lockedCall->initiation_error_code = null;
                    $changed = true;
                }
                if ($lockedCall->status === CallStatus::Reserved) {
                    $lockedCall->status = CallStatus::Connecting;
                    $changed = true;
                }

                if ($changed) {
                    $lockedCall->save();
                }

                return [
                    'status' => 'dial',
                    'call' => $lockedCall->fresh(),
                    'customer_phone' => $customerPhone,
                    'updated' => $changed,
                ];
            });
        });

        if ($outcome['call'] !== null && ($outcome['updated'] ?? false)) {
            CallUpdated::dispatch($outcome['call']);
        }

        if ($outcome['status'] === 'not_found') {
            return response($this->xmlBuilder->hangup(), 404, [
                'Content-Type' => 'application/xml; charset=utf-8',
            ]);
        }

        if ($outcome['status'] === 'forbidden') {
            return response($this->xmlBuilder->hangup(), 403, [
                'Content-Type' => 'application/xml; charset=utf-8',
            ]);
        }

        if ($outcome['status'] !== 'dial') {
            return response($this->xmlBuilder->hangup(), 200, [
                'Content-Type' => 'application/xml; charset=utf-8',
            ]);
        }

        $xml = $this->xmlBuilder->dialCustomer(
            $outcome['call'],
            $outboundNumber,
            $outcome['customer_phone'],
        );

        return response($xml, 200, [
            'Content-Type' => 'application/xml; charset=utf-8',
        ]);
    }

    public function ring(Request $request): Response
    {
        $this->persistAndQueue($request, 'ring');

        return response('', 200);
    }

    public function hangup(Request $request): Response
    {
        $this->persistAndQueue($request, 'hangup');

        return response('', 200);
    }

    public function dialCallback(Request $request): Response
    {
        $this->persistAndQueue($request, 'dial-callback');

        return response('', 200);
    }

    public function dialAction(Request $request): Response
    {
        $this->persistAndQueue($request, 'dial-action');

        return response($this->xmlBuilder->emptyResponse(), 200, [
            'Content-Type' => 'application/xml; charset=utf-8',
        ]);
    }

    private function persistAndQueue(Request $request, string $handler): void
    {
        $sanitized = $this->sanitizer->sanitize($request, $handler);
        $uniqueKey = $this->sanitizer->uniqueKey($handler, $sanitized);
        $nowUtc = CarbonImmutable::now('UTC');

        $eventToDispatch = DB::transaction(function () use ($sanitized, $uniqueKey, $nowUtc): ?int {
            $existing = WebhookEvent::query()->where('unique_key', $uniqueKey)->lockForUpdate()->first();
            if ($existing !== null) {
                if ($existing->processed_at !== null) {
                    return null;
                }

                // Only re-dispatch an unprocessed event if dispatch previously failed or stalled > 10s
                if ($existing->last_dispatched_at === null || $existing->last_dispatched_at->lte($nowUtc->subSeconds(10))) {
                    $existing->forceFill(['last_dispatched_at' => $nowUtc])->save();

                    return $existing->id;
                }

                return null;
            }

            try {
                $created = WebhookEvent::query()->create([
                    'provider' => 'plivo',
                    'unique_key' => $uniqueKey,
                    'payload' => $sanitized,
                    'processed_at' => null,
                    'last_dispatched_at' => $nowUtc,
                ]);

                return $created->id;
            } catch (UniqueConstraintViolationException|QueryException) {
                return null;
            }
        });

        if ($eventToDispatch !== null) {
            try {
                ProcessPlivoWebhookEvent::dispatch($eventToDispatch);
            } catch (\Throwable $e) {
                // Ensure failed queue dispatch clears last_dispatched_at so retries/recovery pick it up
                WebhookEvent::query()
                    ->whereKey($eventToDispatch)
                    ->whereNull('processed_at')
                    ->update([
                        'last_dispatched_at' => null,
                        'last_error' => substr($e->getMessage(), 0, 250),
                    ]);
            }
        }
    }
}
