<?php

use App\Contracts\PlivoClient;
use App\Enums\CallDirection;
use App\Enums\CallInitiationState;
use App\Enums\CallStatus;
use App\Events\CallUpdated;
use App\Exceptions\PlivoAmbiguousFailureException;
use App\Exceptions\PlivoDefinitiveFailureException;
use App\Jobs\StartPlivoCall;
use App\Models\Branch;
use App\Models\Call;
use App\Models\User;
use App\Services\StartOutboundCall;
use App\Services\Telephony\LivePlivoClient;
use App\Services\Telephony\NullPlivoClient;
use App\Services\Telephony\PlivoWebhookUrlBuilder;
use App\Services\Telephony\RecoverAmbiguousCall;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request as Psr7Request;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Plivo\Authentication\BasicAuth;
use Plivo\HttpClients\PlivoGuzzleHttpClient;
use Plivo\RestClient;

uses(RefreshDatabase::class);

function buildMockedLivePlivoClient(array $responses, array &$history = []): LivePlivoClient
{
    $mock = new MockHandler($responses);
    $stack = HandlerStack::create($mock);
    $stack->push(Middleware::history($history));

    $guzzle = new GuzzleClient(['handler' => $stack, 'http_errors' => false]);
    $rest = new RestClient('MA_TEST_AUTH_ID', 'test_auth_token_123');
    $rest->client->setHttpClientHandler(
        new PlivoGuzzleHttpClient($guzzle, new BasicAuth('MA_TEST_AUTH_ID', 'test_auth_token_123'))
    );

    return new LivePlivoClient(new PlivoWebhookUrlBuilder(), $rest);
}

it('disables live Plivo calling by default in automated tests', function () {
    expect(config('services.plivo.live_enabled'))->toBeFalse()
        ->and(app(PlivoClient::class))->toBeInstanceOf(NullPlivoClient::class);
});

it('fails safely when live mode is enabled with incomplete credentials or non-HTTPS URLs', function () {
    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create([
        'branch_id' => $branch->id,
        'registered_phone' => '+919000000101',
    ]);
    $call = Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $emp->id,
        'direction' => CallDirection::Outbound,
        'status' => CallStatus::Reserved,
        'counterparty_phone' => '+919876543210',
    ]);

    config([
        'services.plivo.live_enabled' => true,
        'services.plivo.auth_id' => '',
        'services.plivo.auth_token' => '',
        'services.plivo.outbound_number' => '+918000000000',
        'services.plivo.webhook_base_url' => 'https://api.myconnect.test',
    ]);

    $client = app(LivePlivoClient::class);

    expect(fn () => $client->initiateOutboundCall($call, '+919000000101', '+919876543210'))
        ->toThrow(PlivoDefinitiveFailureException::class);

    // Non-HTTPS webhook URL must also fail safely
    config([
        'services.plivo.auth_id' => 'MA_TEST_ID',
        'services.plivo.auth_token' => 'secret_token',
        'services.plivo.outbound_number' => '+918000000000',
        'services.plivo.webhook_base_url' => 'http://insecure.local',
    ]);

    expect(fn () => $client->initiateOutboundCall($call, '+919000000101', '+919876543210'))
        ->toThrow(PlivoDefinitiveFailureException::class);
});

it('initiates employee phone first outside database row locks and persists provider_request_uuid', function () {
    Event::fake([CallUpdated::class]);

    config([
        'services.plivo.live_enabled' => true,
        'services.plivo.auth_id' => 'MA_TEST_AUTH_ID',
        'services.plivo.auth_token' => 'test_auth_token_123',
        'services.plivo.outbound_number' => '+918012345678',
        'services.plivo.webhook_base_url' => 'https://api.myconnect.test',
    ]);

    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create([
        'branch_id' => $branch->id,
        'registered_phone' => '+919000000101',
    ]);
    $call = Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $emp->id,
        'direction' => CallDirection::Outbound,
        'status' => CallStatus::Reserved,
        'counterparty_phone' => '+919876543210',
        'initiation_state' => CallInitiationState::Pending,
    ]);

    $history = [];
    $txDepthDuringHttp = null;
    $baselineTxDepth = DB::transactionLevel();
    $mockedLive = buildMockedLivePlivoClient([
        new Psr7Response(201, ['Content-Type' => 'application/json'], json_encode([
            'api_id' => 'api-123',
            'message' => 'call fired',
            'request_uuid' => 'req-uuid-98765',
        ])),
    ], $history);

    $spyClient = new class($mockedLive, $txDepthDuringHttp) implements PlivoClient
    {
        public function __construct(
            private readonly LivePlivoClient $inner,
            public ?int &$txDepth,
        ) {}

        public function initiateOutboundCall(Call $call, string $employeePhone, string $customerPhone): ?string
        {
            $this->txDepth = DB::transactionLevel();

            return $this->inner->initiateOutboundCall($call, $employeePhone, $customerPhone);
        }
    };

    (new StartPlivoCall($call->id))->handle($spyClient);

    // Must execute outside any transaction opened by StartPlivoCall (baselineTxDepth === outer RefreshDatabase tx)
    expect($txDepthDuringHttp)->toBe($baselineTxDepth)
        ->and($history)->toHaveCount(1);

    $sentPayload = json_decode((string) $history[0]['request']->getBody(), true);
    expect($sentPayload['from'])->toBe('918012345678')
        ->and($sentPayload['to'])->toBe('919000000101')
        ->and($sentPayload['answer_url'])->toBe("https://api.myconnect.test/webhooks/plivo/outbound/answer?call_id={$call->id}")
        ->and($sentPayload['ring_url'])->toBe("https://api.myconnect.test/webhooks/plivo/outbound/ring?call_id={$call->id}")
        ->and($sentPayload['hangup_url'])->toBe("https://api.myconnect.test/webhooks/plivo/outbound/hangup?call_id={$call->id}")
        ->and($sentPayload['answer_method'])->toBe('POST')
        ->and($sentPayload['ring_method'])->toBe('POST')
        ->and($sentPayload['hangup_method'])->toBe('POST');

    $fresh = $call->fresh();
    expect($fresh->provider_request_uuid)->toBe('req-uuid-98765')
        ->and($fresh->employee_leg_uuid)->toBeNull()
        ->and($fresh->customer_leg_uuid)->toBeNull()
        ->and($fresh->initiation_state)->toBe(CallInitiationState::Initiated)
        ->and($fresh->status)->toBe(CallStatus::Connecting)
        ->and($fresh->initiation_attempts)->toBe(1);

    // Duplicate queued job execution does NOT fire another Plivo HTTP request
    (new StartPlivoCall($call->id))->handle($spyClient);
    expect($history)->toHaveCount(1);

    Event::assertDispatched(CallUpdated::class, 1);
});

it('marks definitively rejected 4xx Plivo calls as Failed and unblocks employee', function () {
    config([
        'services.plivo.live_enabled' => true,
        'services.plivo.auth_id' => 'MA_TEST_AUTH_ID',
        'services.plivo.auth_token' => 'test_auth_token_123',
        'services.plivo.outbound_number' => '+918012345678',
        'services.plivo.webhook_base_url' => 'https://api.myconnect.test',
    ]);

    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create([
        'branch_id' => $branch->id,
        'registered_phone' => '+919000000101',
    ]);
    $call = Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $emp->id,
        'direction' => CallDirection::Outbound,
        'status' => CallStatus::Reserved,
        'counterparty_phone' => '+919876543210',
        'initiation_state' => CallInitiationState::Pending,
    ]);

    $history = [];
    $live = buildMockedLivePlivoClient([
        new Psr7Response(400, ['Content-Type' => 'application/json'], json_encode([
            'api_id' => 'api-400',
            'error' => 'Invalid destination number',
        ])),
    ], $history);

    (new StartPlivoCall($call->id))->handle($live);

    $fresh = $call->fresh();
    expect($fresh->initiation_state)->toBe(CallInitiationState::Failed)
        ->and($fresh->status)->toBe(CallStatus::Failed)
        ->and($fresh->ended_at)->not->toBeNull()
        ->and($fresh->disposition_required)->toBeFalse();

    // Employee can immediately place another call once definitively failed
    $res = app(StartOutboundCall::class)->execute($emp, (string) Str::uuid(), phone: '+919811111111');
    expect($res['created'])->toBeTrue();
});

it('preserves Ambiguous state on network timeout without blind retry and allows controlled recovery', function () {
    config([
        'services.plivo.live_enabled' => true,
        'services.plivo.auth_id' => 'MA_TEST_AUTH_ID',
        'services.plivo.auth_token' => 'test_auth_token_123',
        'services.plivo.outbound_number' => '+918012345678',
        'services.plivo.webhook_base_url' => 'https://api.myconnect.test',
    ]);

    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create([
        'branch_id' => $branch->id,
        'registered_phone' => '+919000000101',
    ]);
    $call = Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $emp->id,
        'direction' => CallDirection::Outbound,
        'status' => CallStatus::Reserved,
        'counterparty_phone' => '+919876543210',
        'initiation_state' => CallInitiationState::Pending,
    ]);

    $history = [];
    $live = buildMockedLivePlivoClient([
        new ConnectException('cURL error 28: Operation timed out', new Psr7Request('POST', 'https://api.plivo.com')),
    ], $history);

    (new StartPlivoCall($call->id))->handle($live);

    $fresh = $call->fresh();
    expect($fresh->initiation_state)->toBe(CallInitiationState::Ambiguous)
        ->and($fresh->initiation_error_code)->toBe('plivo_network_or_timeout')
        ->and($fresh->status)->toBe(CallStatus::Reserved)
        ->and($history)->toHaveCount(1);

    // Retrying StartPlivoCall job will NEVER place a duplicate Plivo request
    (new StartPlivoCall($call->id))->handle($live);
    expect($history)->toHaveCount(1);

    // Controlled recovery resolves the ambiguous call safely without re-dialing
    $recovered = app(RecoverAmbiguousCall::class)->recoverAsFailed($fresh);
    expect($recovered->status)->toBe(CallStatus::Failed)
        ->and($recovered->initiation_state)->toBe(CallInitiationState::Failed);
});
