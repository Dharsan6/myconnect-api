<?php

use App\Contracts\PlivoClient;
use App\Enums\CallDirection;
use App\Enums\CallInitiationState;
use App\Enums\CallStatus;
use App\Enums\Disposition;
use App\Events\CallDispositionRequired;
use App\Events\CallUpdated;
use App\Jobs\ProcessPlivoWebhookEvent;
use App\Jobs\StartPlivoCall;
use App\Models\Branch;
use App\Models\Call;
use App\Models\Customer;
use App\Models\Lead;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Services\StartOutboundCall;
use App\Services\Telephony\PlivoV3SignatureValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function postSignedPlivoWebhook(
    $testCase,
    string $path,
    int $callId,
    array $params,
    string $token = 'plivo_secret_token_test',
): \Illuminate\Testing\TestResponse {
    $fullUrl = "https://api.myconnect.test{$path}?call_id={$callId}";
    $nonce = 'nonce-'.bin2hex(random_bytes(8));
    $sig = app(PlivoV3SignatureValidator::class)->computeSignature('POST', $fullUrl, $nonce, $token, $params);

    return $testCase->post("{$path}?call_id={$callId}", $params, [
        'X-Plivo-Signature-V3' => $sig,
        'X-Plivo-Signature-V3-Nonce' => $nonce,
    ]);
}

beforeEach(function () {
    config([
        'services.plivo.auth_token' => 'plivo_secret_token_test',
        'services.plivo.outbound_number' => '+918012345678',
        'services.plivo.webhook_base_url' => 'https://api.myconnect.test',
    ]);
});

it('tracks the full connected outbound lifecycle, redacts PII from webhook_events, integrates with /me, /me/today, and unlocks after disposition', function () {
    Event::fake([CallUpdated::class, CallDispositionRequired::class]);

    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create([
        'branch_id' => $branch->id,
        'registered_phone' => '+919000000101',
    ]);
    $customer = Customer::factory()->create(['branch_id' => $branch->id, 'phone' => '+919876543210']);
    $lead = Lead::factory()->create(['branch_id' => $branch->id, 'customer_id' => $customer->id, 'assigned_to' => $emp->id]);

    $call = Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $emp->id,
        'lead_id' => $lead->id,
        'customer_id' => $customer->id,
        'direction' => CallDirection::Outbound,
        'status' => CallStatus::Reserved,
        'provider_request_uuid' => 'req-full-1',
        'counterparty_phone' => '+919876543210',
        'initiation_state' => CallInitiationState::Initiated,
    ]);

    // 1. Employee leg ringing -> connecting
    postSignedPlivoWebhook($this, '/webhooks/plivo/outbound/ring', $call->id, [
        'CallUUID' => 'a-leg-1',
        'RequestUUID' => 'req-full-1',
        'CallStatus' => 'ringing',
        'Event' => 'Ring',
        'From' => '+918012345678',
        'To' => '+919000000101',
    ])->assertStatus(200);

    $fresh = $call->fresh();
    expect($fresh->status)->toBe(CallStatus::Connecting)
        ->and($fresh->employee_leg_uuid)->toBe('a-leg-1')
        ->and($fresh->disposition_required)->toBeFalse();

    // 2. Employee answers A-leg -> still connecting, customer NOT answered yet
    postSignedPlivoWebhook($this, '/webhooks/plivo/outbound/answer', $call->id, [
        'CallUUID' => 'a-leg-1',
        'RequestUUID' => 'req-full-1',
        'CallStatus' => 'in-progress',
        'Event' => 'StartApp',
    ])->assertStatus(200);

    $fresh = $call->fresh();
    expect($fresh->status)->toBe(CallStatus::Connecting)
        ->and($fresh->answered_at)->toBeNull()
        ->and($fresh->disposition_required)->toBeFalse();

    // 3. Customer leg ringing -> still connecting
    postSignedPlivoWebhook($this, '/webhooks/plivo/outbound/dial-callback', $call->id, [
        'DialAction' => 'ring',
        'DialALegUUID' => 'a-leg-1',
        'DialBLegUUID' => 'b-leg-1',
        'DialBLegStatus' => 'ringing',
        'DialBLegFrom' => '+918012345678',
        'DialBLegTo' => '+919876543210',
    ])->assertStatus(200);

    expect($call->fresh()->status)->toBe(CallStatus::Connecting)
        ->and($call->fresh()->disposition_required)->toBeFalse();

    // 4. Customer leg answers -> Answered, answered_at recorded, disposition_required = true
    postSignedPlivoWebhook($this, '/webhooks/plivo/outbound/dial-callback', $call->id, [
        'DialAction' => 'answer',
        'DialALegUUID' => 'a-leg-1',
        'DialBLegUUID' => 'b-leg-1',
        'DialBLegStatus' => 'in-progress',
    ])->assertStatus(200);

    $fresh = $call->fresh();
    expect($fresh->status)->toBe(CallStatus::Answered)
        ->and($fresh->customer_leg_uuid)->toBe('b-leg-1')
        ->and($fresh->answered_at)->not->toBeNull()
        ->and($fresh->disposition_required)->toBeTrue();

    Event::assertDispatched(CallDispositionRequired::class, 1);

    // 5. Connected call ends -> Ended with duration_seconds
    postSignedPlivoWebhook($this, '/webhooks/plivo/outbound/dial-callback', $call->id, [
        'DialAction' => 'hangup',
        'DialALegUUID' => 'a-leg-1',
        'DialBLegUUID' => 'b-leg-1',
        'DialBLegStatus' => 'completed',
        'DialBLegDuration' => '47',
    ])->assertStatus(200);

    postSignedPlivoWebhook($this, '/webhooks/plivo/outbound/hangup', $call->id, [
        'CallUUID' => 'a-leg-1',
        'RequestUUID' => 'req-full-1',
        'CallStatus' => 'completed',
        'Duration' => '55',
        'Event' => 'Hangup',
    ])->assertStatus(200);

    $fresh = $call->fresh();
    expect($fresh->status)->toBe(CallStatus::Ended)
        ->and($fresh->ended_at)->not->toBeNull()
        ->and($fresh->duration_seconds)->toBe(47)
        ->and($fresh->disposition_required)->toBeTrue();

    // PII redaction check: raw phone numbers must never appear in persisted webhook_events.payload
    $rawEventDump = WebhookEvent::query()->get()->pluck('payload')->toJson();
    expect($rawEventDump)
        ->not->toContain('+919876543210')
        ->not->toContain('+919000000101')
        ->not->toContain('+918012345678');

    // Integrate with /me, /me/today, /calls, and disposition unlock
    Sanctum::actingAs($emp);
    $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('pending_call_id', (string) $call->id);
    $this->getJson('/api/v1/me/today')->assertOk()->assertJsonPath('pending_outcome.id', (string) $call->id);

    $this->putJson("/api/v1/calls/{$call->id}/disposition", [
        'disposition' => Disposition::Converted->value,
        'notes' => 'Customer confirmed signup.',
    ])->assertOk();

    // Late duplicate webhook never overwrites saved disposition or emits duplicate events
    postSignedPlivoWebhook($this, '/webhooks/plivo/outbound/dial-action', $call->id, [
        'DialAction' => 'completed',
        'DialStatus' => 'completed',
        'DialALegUUID' => 'a-leg-1',
        'DialBLegUUID' => 'b-leg-1',
    ])->assertStatus(200);

    $afterLate = $call->fresh();
    expect($afterLate->disposition)->toBe(Disposition::Converted)
        ->and($afterLate->disposition_saved_at)->not->toBeNull();

    // Subsequent call reservation succeeds & /me shows null pending_call_id
    $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('pending_call_id', null);
    $this->getJson('/api/v1/me/activity?range=today')
        ->assertOk()
        ->assertJsonPath('counts.answered_calls', 1)
        ->assertJsonPath('counts.conversions', 1);
});

it('does NOT require disposition when employee answers and hangs up before customer answers', function () {
    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create(['branch_id' => $branch->id, 'registered_phone' => '+919000000101']);
    $call = Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $emp->id,
        'direction' => CallDirection::Outbound,
        'status' => CallStatus::Connecting,
        'provider_request_uuid' => 'req-emp-only',
        'counterparty_phone' => '+919876543210',
    ]);

    // Employee answered
    postSignedPlivoWebhook($this, '/webhooks/plivo/outbound/answer', $call->id, [
        'CallUUID' => 'a-leg-only',
        'RequestUUID' => 'req-emp-only',
        'CallStatus' => 'in-progress',
        'Event' => 'StartApp',
    ])->assertStatus(200);

    // Employee hangs up while B-leg is still unanswered (Plivo sends CallStatus=completed for A-leg!)
    postSignedPlivoWebhook($this, '/webhooks/plivo/outbound/hangup', $call->id, [
        'CallUUID' => 'a-leg-only',
        'RequestUUID' => 'req-emp-only',
        'CallStatus' => 'completed',
        'Duration' => '12',
        'Event' => 'Hangup',
    ])->assertStatus(200);

    // Dial action confirms B-leg was canceled / never answered
    postSignedPlivoWebhook($this, '/webhooks/plivo/outbound/dial-action', $call->id, [
        'DialALegUUID' => 'a-leg-only',
        'DialStatus' => 'cancel',
    ])->assertStatus(200);

    $fresh = $call->fresh();
    expect($fresh->status)->toBe(CallStatus::Unanswered)
        ->and($fresh->answered_at)->toBeNull()
        ->and($fresh->disposition_required)->toBeFalse();

    // Employee is NOT blocked and ActivityMetrics does NOT count employee-only answer
    Sanctum::actingAs($emp);
    $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('pending_call_id', null);
    $this->getJson('/api/v1/me/activity?range=today')
        ->assertOk()
        ->assertJsonPath('counts.answered_calls', 0);

    $next = app(StartOutboundCall::class)->execute($emp, (string) Str::uuid(), phone: '+919811122233');
    expect($next['created'])->toBeTrue();
});

it('handles busy, unanswered, failed outcomes and out-of-order/delayed-answer webhooks without regressing terminal state', function () {
    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create(['branch_id' => $branch->id]);

    // 1. Employee busy & no-answer
    $empBusyCall = Call::factory()->create(['branch_id' => $branch->id, 'employee_id' => $emp->id, 'status' => CallStatus::Connecting]);
    postSignedPlivoWebhook($this, '/webhooks/plivo/outbound/hangup', $empBusyCall->id, [
        'CallUUID' => 'a-busy',
        'CallStatus' => 'busy',
        'Event' => 'Hangup',
    ])->assertStatus(200);
    expect($empBusyCall->fresh()->status)->toBe(CallStatus::Busy)
        ->and($empBusyCall->fresh()->disposition_required)->toBeFalse();

    $empNoAnswerCall = Call::factory()->create(['branch_id' => $branch->id, 'employee_id' => $emp->id, 'status' => CallStatus::Connecting]);
    postSignedPlivoWebhook($this, '/webhooks/plivo/outbound/hangup', $empNoAnswerCall->id, [
        'CallUUID' => 'a-na',
        'CallStatus' => 'no-answer',
        'Event' => 'Hangup',
    ])->assertStatus(200);
    expect($empNoAnswerCall->fresh()->status)->toBe(CallStatus::Unanswered)
        ->and($empNoAnswerCall->fresh()->disposition_required)->toBeFalse();

    // 2. Customer busy / no-answer / failed via dial-action & dial-callback
    foreach ([
        ['busy', CallStatus::Busy],
        ['no-answer', CallStatus::Unanswered],
        ['failed', CallStatus::Failed],
    ] as [$dialStatus, $expectedStatus]) {
        $c = Call::factory()->create(['branch_id' => $branch->id, 'employee_id' => $emp->id, 'status' => CallStatus::Connecting]);
        postSignedPlivoWebhook($this, '/webhooks/plivo/outbound/dial-action', $c->id, [
            'DialALegUUID' => "a-{$dialStatus}",
            'DialStatus' => $dialStatus,
        ])->assertStatus(200);

        expect($c->fresh()->status)->toBe($expectedStatus)
            ->and($c->fresh()->disposition_required)->toBeFalse();
    }

    // 3. Delayed customer-answer evidence arriving AFTER premature A-leg hangup:
    // Must NOT regress to Connecting/Answered and must move cleanly to Ended + disposition_required = true
    $delayedCall = Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $emp->id,
        'status' => CallStatus::Connecting,
        'provider_request_uuid' => 'req-delay-1',
    ]);

    postSignedPlivoWebhook($this, '/webhooks/plivo/outbound/hangup', $delayedCall->id, [
        'CallUUID' => 'a-delay-1',
        'RequestUUID' => 'req-delay-1',
        'CallStatus' => 'completed',
        'Event' => 'Hangup',
    ])->assertStatus(200);

    expect($delayedCall->fresh()->status)->toBe(CallStatus::Unanswered);

    // Delayed dial-callback(answer) arrives after hangup!
    postSignedPlivoWebhook($this, '/webhooks/plivo/outbound/dial-callback', $delayedCall->id, [
        'DialAction' => 'answer',
        'DialALegUUID' => 'a-delay-1',
        'DialBLegUUID' => 'b-delay-1',
        'DialBLegStatus' => 'in-progress',
    ])->assertStatus(200);

    // Stays terminal (Ended), never Connecting/Answered, and captures mandatory disposition requirement!
    $reconciled = $delayedCall->fresh();
    expect($reconciled->status)->toBe(CallStatus::Ended)
        ->and($reconciled->answered_at)->not->toBeNull()
        ->and($reconciled->customer_leg_uuid)->toBe('b-delay-1')
        ->and($reconciled->disposition_required)->toBeTrue();

    // Out-of-order stale ring event after terminal Ended never regresses status
    postSignedPlivoWebhook($this, '/webhooks/plivo/outbound/ring', $delayedCall->id, [
        'CallUUID' => 'a-delay-1',
        'RequestUUID' => 'req-delay-1',
        'CallStatus' => 'ringing',
        'Event' => 'Ring',
    ])->assertStatus(200);

    expect($delayedCall->fresh()->status)->toBe(CallStatus::Ended);
});

it('handles duplicate webhooks idempotently and reconciles webhooks arriving before StartPlivoCall persists request_uuid', function () {
    Queue::fake();

    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create(['branch_id' => $branch->id, 'registered_phone' => '+919000000101']);
    $call = Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $emp->id,
        'direction' => CallDirection::Outbound,
        'status' => CallStatus::Reserved,
        'provider_request_uuid' => null,
        'employee_leg_uuid' => null,
        'counterparty_phone' => '+919876543210',
        'initiation_state' => CallInitiationState::Claiming,
    ]);

    // Webhook arrives BEFORE StartPlivoCall TX 2 persists provider_request_uuid!
    postSignedPlivoWebhook($this, '/webhooks/plivo/outbound/ring', $call->id, [
        'CallUUID' => 'early-a-leg-1',
        'RequestUUID' => 'early-req-1',
        'CallStatus' => 'ringing',
        'Event' => 'Ring',
    ])->assertStatus(200);

    // Exact duplicate ring webhook does NOT create a second WebhookEvent or second queued job
    postSignedPlivoWebhook($this, '/webhooks/plivo/outbound/ring', $call->id, [
        'CallUUID' => 'early-a-leg-1',
        'RequestUUID' => 'early-req-1',
        'CallStatus' => 'ringing',
        'Event' => 'Ring',
    ])->assertStatus(200);

    Queue::assertPushed(ProcessPlivoWebhookEvent::class, 1);
    expect(WebhookEvent::count())->toBe(1);

    // Run the single queued webhook job
    $event = WebhookEvent::firstOrFail();
    (new ProcessPlivoWebhookEvent($event->id))->handle(app(\App\Services\Telephony\ProcessPlivoCallWebhook::class));

    $fresh = $call->fresh();
    expect($fresh->status)->toBe(CallStatus::Connecting)
        ->and($fresh->employee_leg_uuid)->toBe('early-a-leg-1')
        ->and($fresh->provider_request_uuid)->toBe('early-req-1')
        ->and($fresh->initiation_state)->toBe(CallInitiationState::Initiated)
        ->and($event->fresh()->processed_at)->not->toBeNull();
});
