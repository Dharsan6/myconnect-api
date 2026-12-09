<?php

use App\Enums\CallDirection;
use App\Enums\CallInitiationState;
use App\Enums\CallStatus;
use App\Exceptions\EmployeeBusy;
use App\Exceptions\DispositionRequired;
use App\Exceptions\PlivoAmbiguousFailureException;
use App\Jobs\ProcessPlivoWebhookEvent;
use App\Jobs\StartPlivoCall;
use App\Models\Branch;
use App\Models\Call;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Services\StartOutboundCall;
use App\Services\Telephony\LivePlivoClient;
use App\Services\Telephony\PlivoV3SignatureValidator;
use App\Services\Telephony\PlivoWebhookUrlBuilder;
use App\Services\Telephony\RecoverAmbiguousCall;
use App\Services\Telephony\RecoverUnprocessedWebhookEvents;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request as Psr7Request;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function postSignedSafeguardWebhook(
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
        'services.plivo.auth_id' => 'MA_TEST_AUTH_ID',
        'services.plivo.auth_token' => 'plivo_secret_token_test',
        'services.plivo.outbound_number' => '+918012345678',
        'services.plivo.webhook_base_url' => 'https://api.myconnect.test',
    ]);
});

it('Task 2A: disables Plivo SDK 5xx auto-retries and sends strictly ONE HTTP request on 500, 502, and timeouts', function () {
    config(['services.plivo.live_enabled' => true]);

    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create([
        'branch_id' => $branch->id,
        'registered_phone' => '+919000000101',
    ]);

    foreach ([
        'http_500' => new Psr7Response(500, ['Content-Type' => 'application/json'], json_encode(['error' => 'Internal error'])),
        'http_502' => new Psr7Response(502, ['Content-Type' => 'application/json'], json_encode(['error' => 'Bad gateway'])),
        'connect_timeout' => new ConnectException('Connection timed out', new Psr7Request('POST', 'https://api.plivo.com')),
        'read_timeout' => new RequestException('Read timeout', new Psr7Request('POST', 'https://api.plivo.com')),
    ] as $scenario => $responseOrException) {
        $history = [];
        $mock = new MockHandler([$responseOrException]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $guzzle = new GuzzleClient(['handler' => $stack, 'http_errors' => false]);

        $client = new LivePlivoClient(new PlivoWebhookUrlBuilder(), $guzzle);

        $call = Call::factory()->create([
            'branch_id' => $branch->id,
            'employee_id' => $emp->id,
            'direction' => CallDirection::Outbound,
            'status' => CallStatus::Reserved,
            'counterparty_phone' => '+919876543210',
            'initiation_state' => CallInitiationState::Pending,
        ]);

        (new StartPlivoCall($call->id))->handle($client);

        expect($history)->toHaveCount(1, "Scenario [{$scenario}] sent more than 1 HTTP request")
            ->and($call->fresh()->initiation_state)->toBe(CallInitiationState::Ambiguous)
            ->and($call->fresh()->initiation_attempts)->toBe(1);
    }
});

it('Task 2B: handles legitimate answer_url retry without terminating live call and blocks duplicate dials once B-leg starts', function () {
    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create(['branch_id' => $branch->id]);
    $call = Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $emp->id,
        'direction' => CallDirection::Outbound,
        'status' => CallStatus::Connecting,
        'provider_request_uuid' => 'req-retry-2b',
        'counterparty_phone' => '+919876543210',
    ]);

    $params = [
        'CallUUID' => 'a-leg-2b',
        'RequestUUID' => 'req-retry-2b',
        'CallStatus' => 'in-progress',
        'Event' => 'StartApp',
    ];

    // 1. First answer request issues <Dial> XML and records dial_started_at
    $first = postSignedSafeguardWebhook($this, '/webhooks/plivo/outbound/answer', $call->id, $params);
    $first->assertOk();
    expect($first->getContent())->toContain('<Dial')
        ->and($call->fresh()->dial_started_at)->not->toBeNull();

    // 2. Plivo retries answer_url after lost HTTP XML before B-leg starts -> must NOT <Hangup/> the employee!
    $retry = postSignedSafeguardWebhook($this, '/webhooks/plivo/outbound/answer', $call->id, $params);
    $retry->assertOk();
    expect($retry->getContent())->toContain('<Dial')
        ->and($retry->getContent())->not->toContain('<Hangup')
        ->and(WebhookEvent::where('unique_key', 'plivo:answer:a-leg-2b')->count())->toBe(1);

    // 3. Once B-leg progresses (e.g. DialBLegUUID assigned), replay returns <Hangup/> with zero second dial
    postSignedSafeguardWebhook($this, '/webhooks/plivo/outbound/dial-callback', $call->id, [
        'DialAction' => 'ring',
        'DialALegUUID' => 'a-leg-2b',
        'DialBLegUUID' => 'b-leg-2b',
        'DialBLegStatus' => 'ringing',
    ])->assertOk();

    $lateReplay = postSignedSafeguardWebhook($this, '/webhooks/plivo/outbound/answer', $call->id, $params);
    $lateReplay->assertOk();
    expect($lateReplay->getContent())->toContain('<Hangup')
        ->and($lateReplay->getContent())->not->toContain('<Dial');
});

it('Task 2C: refuses ambiguous call release without verified termination or operator confirmation and handles delayed callbacks after recovery', function () {
    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create([
        'branch_id' => $branch->id,
        'registered_phone' => '+919000000101',
    ]);

    $ambiguousCall = Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $emp->id,
        'direction' => CallDirection::Outbound,
        'status' => CallStatus::Reserved,
        'initiation_state' => CallInitiationState::Ambiguous,
        'initiation_claimed_at' => now()->subHours(2),
        'counterparty_phone' => '+919876543210',
    ]);

    // 1. Timeout elapsed alone MUST refuse recovery and employee remains blocked
    expect(fn () => app(RecoverAmbiguousCall::class)->recover($ambiguousCall))
        ->toThrow(PlivoAmbiguousFailureException::class);

    expect($ambiguousCall->fresh()->status)->toBe(CallStatus::Reserved);
    expect(fn () => app(StartOutboundCall::class)->execute($emp, (string) Str::uuid(), phone: '+919811111111'))
        ->toThrow(EmployeeBusy::class);

    // Artisan command without --confirmed-in-plivo-console refuses with exit failure
    $exitCode = Artisan::call('calls:recover-ambiguous', ['call_id' => $ambiguousCall->id]);
    expect($exitCode)->not->toBe(0)
        ->and($ambiguousCall->fresh()->status)->toBe(CallStatus::Reserved);

    // 2. Explicit operator confirmation releases call cleanly as Failed
    $okCode = Artisan::call('calls:recover-ambiguous', [
        'call_id' => $ambiguousCall->id,
        '--confirmed-in-plivo-console' => true,
    ]);
    expect($okCode)->toBe(0)
        ->and($ambiguousCall->fresh()->status)->toBe(CallStatus::Failed);

    // 3. Delayed callback arriving AFTER attempted recovery proves customer actually answered ->
    // reconciles to Ended with mandatory disposition enforced!
    postSignedSafeguardWebhook($this, '/webhooks/plivo/outbound/dial-callback', $ambiguousCall->id, [
        'DialAction' => 'answer',
        'DialALegUUID' => 'a-leg-late-2c',
        'DialBLegUUID' => 'b-leg-late-2c',
        'DialBLegStatus' => 'in-progress',
    ])->assertOk();

    $reconciled = $ambiguousCall->fresh();
    expect($reconciled->status)->toBe(CallStatus::Ended)
        ->and($reconciled->answered_at)->not->toBeNull()
        ->and($reconciled->disposition_required)->toBeTrue();

    expect(fn () => app(StartOutboundCall::class)->execute($emp, (string) Str::uuid(), phone: '+919822222222'))
        ->toThrow(DispositionRequired::class);
});

it('Task 2D: prevents bypass during delayed customer-answer window and unblocks only after reliable B-leg non-answer proof', function () {
    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create([
        'branch_id' => $branch->id,
        'registered_phone' => '+919000000101',
    ]);

    $call = Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $emp->id,
        'direction' => CallDirection::Outbound,
        'status' => CallStatus::Connecting,
        'provider_request_uuid' => 'req-2d-1',
        'counterparty_phone' => '+919876543210',
    ]);

    // Employee answers -> <Dial> issued (dial_started_at recorded, b_leg_reconciled_at null)
    postSignedSafeguardWebhook($this, '/webhooks/plivo/outbound/answer', $call->id, [
        'CallUUID' => 'a-leg-2d',
        'RequestUUID' => 'req-2d-1',
        'CallStatus' => 'in-progress',
        'Event' => 'StartApp',
    ])->assertOk();

    // 1. Employee hangup arrives BEFORE customer answer evidence
    postSignedSafeguardWebhook($this, '/webhooks/plivo/outbound/hangup', $call->id, [
        'CallUUID' => 'a-leg-2d',
        'RequestUUID' => 'req-2d-1',
        'CallStatus' => 'completed',
        'Duration' => '8',
        'Event' => 'Hangup',
    ])->assertOk();

    expect($call->fresh()->status)->toBe(CallStatus::Unanswered)
        ->and($call->fresh()->b_leg_reconciled_at)->toBeNull();

    // 2 & 3. While customer answer evidence is delayed, employee CANNOT bypass with a new outbound call
    expect(fn () => app(StartOutboundCall::class)->execute($emp, (string) Str::uuid(), phone: '+919811111111'))
        ->toThrow(EmployeeBusy::class);

    // 4. Delayed customer answer arrives
    postSignedSafeguardWebhook($this, '/webhooks/plivo/outbound/dial-callback', $call->id, [
        'DialAction' => 'answer',
        'DialALegUUID' => 'a-leg-2d',
        'DialBLegUUID' => 'b-leg-2d',
        'DialBLegStatus' => 'in-progress',
    ])->assertOk();

    // 5. Required disposition remains strictly enforced (409 DISPOSITION_REQUIRED)
    $fresh = $call->fresh();
    expect($fresh->status)->toBe(CallStatus::Ended)
        ->and($fresh->disposition_required)->toBeTrue()
        ->and($fresh->b_leg_reconciled_at)->not->toBeNull();

    expect(fn () => app(StartOutboundCall::class)->execute($emp, (string) Str::uuid(), phone: '+919811111111'))
        ->toThrow(DispositionRequired::class);

    // Separate case: reliable non-answer terminal evidence (dial-action no-answer) DOES release employee immediately
    $unansweredCall = Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $emp->id,
        'direction' => CallDirection::Outbound,
        'status' => CallStatus::Connecting,
        'dial_started_at' => now()->subSeconds(20),
        'b_leg_reconciled_at' => null,
        'counterparty_phone' => '+919876543211',
    ]);
    // Clear first call pending disposition to test reliable non-answer release cleanly
    $fresh->forceFill(['disposition_saved_at' => now()])->save();

    postSignedSafeguardWebhook($this, '/webhooks/plivo/outbound/dial-action', $unansweredCall->id, [
        'DialALegUUID' => 'a-leg-2d-na',
        'DialStatus' => 'no-answer',
    ])->assertOk();

    expect($unansweredCall->fresh()->status)->toBe(CallStatus::Unanswered)
        ->and($unansweredCall->fresh()->b_leg_reconciled_at)->not->toBeNull()
        ->and($unansweredCall->fresh()->disposition_required)->toBeFalse();

    $next = app(StartOutboundCall::class)->execute($emp, (string) Str::uuid(), phone: '+919811111111');
    expect($next['created'])->toBeTrue();
});

it('Task 2E: recovers orphaned unprocessed webhook events on duplicate retry and via recovery command', function () {
    Queue::fake();

    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create(['branch_id' => $branch->id]);
    $call = Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $emp->id,
        'status' => CallStatus::Connecting,
    ]);

    // Simulate a WebhookEvent persisted before queue dispatch crashed (last_dispatched_at = null, processed_at = null)
    $orphaned = WebhookEvent::query()->create([
        'provider' => 'plivo',
        'unique_key' => 'plivo:dial-callback:a-orphan:b-orphan:answer:in-progress',
        'payload' => [
            'handler' => 'dial-callback',
            'call_id' => (string) $call->id,
            'DialAction' => 'answer',
            'DialALegUUID' => 'a-orphan',
            'DialBLegUUID' => 'b-orphan',
            'DialBLegStatus' => 'in-progress',
        ],
        'processed_at' => null,
        'last_dispatched_at' => null,
    ]);

    // 1. Duplicate webhook delivery sees processed_at === null and last_dispatched_at === null -> re-dispatches!
    postSignedSafeguardWebhook($this, '/webhooks/plivo/outbound/dial-callback', $call->id, [
        'DialAction' => 'answer',
        'DialALegUUID' => 'a-orphan',
        'DialBLegUUID' => 'b-orphan',
        'DialBLegStatus' => 'in-progress',
    ])->assertOk();

    Queue::assertPushed(ProcessPlivoWebhookEvent::class, 1);

    // 2. Recovery service also safely recovers stale unprocessed events (e.g. > 10s without completion)
    $orphaned->forceFill(['last_dispatched_at' => now()->subMinutes(2)])->save();
    $count = app(RecoverUnprocessedWebhookEvents::class)->recover(10);
    expect($count)->toBe(1);
    Queue::assertPushed(ProcessPlivoWebhookEvent::class, 2);

    // Once processed_at is set, neither duplicates nor recovery re-dispatch
    $orphaned->forceFill(['processed_at' => now()])->save();
    expect(app(RecoverUnprocessedWebhookEvents::class)->recover(0))->toBe(0);
});
