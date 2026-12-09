<?php

use App\Contracts\PlivoClient;
use App\Enums\CallDirection;
use App\Enums\CallStatus;
use App\Enums\FollowUpReason;
use App\Jobs\StartPlivoCall;
use App\Models\Branch;
use App\Models\Call;
use App\Models\Customer;
use App\Models\FollowUp;
use App\Models\Lead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spectator\Spectator;

uses(RefreshDatabase::class);

beforeEach(function () {
    Spectator::using('openapi.yaml');
});

function assertMatchesOpenApiCallPayload(array $payload): void
{
    expect($payload)->toHaveKeys([
        'id', 'direction', 'status', 'lead_id', 'customer_id', 'customer_name',
        'counterparty_phone_masked', 'started_at', 'answered_at', 'ended_at',
        'duration_seconds', 'disposition_required', 'disposition', 'notes',
    ]);

    expect($payload['id'])->toBeString()
        ->and($payload['direction'])->toBeIn(['outbound', 'inbound'])
        ->and($payload['status'])->toBeIn(['reserved', 'connecting', 'answered', 'busy', 'unanswered', 'failed', 'ended'])
        ->and($payload['disposition_required'])->toBeBool()
        ->and($payload)->not->toHaveKeys(['employee_leg_uuid', 'customer_leg_uuid', 'counterparty_phone', 'storage_key']);
}

it('reserves an outbound call for lead, follow-up (including unmatched), and direct phone targets', function () {
    Queue::fake();

    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create([
        'branch_id' => $branch->id,
        'registered_phone' => '+919000000101',
    ]);
    $customer = Customer::factory()->create(['branch_id' => $branch->id, 'phone' => '+919876543210']);
    $lead = Lead::factory()->create(['branch_id' => $branch->id, 'customer_id' => $customer->id, 'assigned_to' => $emp->id]);
    $unmatchedFollowUp = FollowUp::factory()->create([
        'branch_id' => $branch->id,
        'assigned_to' => $emp->id,
        'lead_id' => null,
        'customer_id' => null,
        'callback_phone' => '+919811122233',
        'reason' => FollowUpReason::MissedCall,
    ]);

    Sanctum::actingAs($emp);

    // 1. Lead target -> 201
    $leadRes = $this->postJson('/api/v1/calls', [
        'lead_id' => (string) $lead->id,
        'client_request_id' => (string) Str::uuid(),
    ]);
    $leadRes->assertValidRequest()->assertStatus(201);
    assertMatchesOpenApiCallPayload($leadRes->json());
    expect($leadRes->json('status'))->toBe('reserved')
        ->and($leadRes->json('direction'))->toBe('outbound')
        ->and($leadRes->json('lead_id'))->toBe((string) $lead->id)
        ->and($leadRes->json('customer_id'))->toBe((string) $customer->id)
        ->and($leadRes->json('counterparty_phone_masked'))->toBe('+91 98••• ••210');

    // Clear active status so next target test can proceed
    Call::whereKey($leadRes->json('id'))->update(['status' => CallStatus::Ended]);

    // 2. Unmatched follow-up target -> 201
    $fuRes = $this->postJson('/api/v1/calls', [
        'follow_up_id' => (string) $unmatchedFollowUp->id,
        'client_request_id' => (string) Str::uuid(),
    ]);
    $fuRes->assertValidRequest()->assertStatus(201);
    assertMatchesOpenApiCallPayload($fuRes->json());
    expect($fuRes->json('customer_id'))->toBeNull()
        ->and($fuRes->json('counterparty_phone_masked'))->toBe('+91 98••• ••233');

    Call::whereKey($fuRes->json('id'))->update(['status' => CallStatus::Ended]);

    // 3. Direct phone target -> 201, does not attach CRM customer
    $phoneRes = $this->postJson('/api/v1/calls', [
        'phone' => '+919800001234',
        'client_request_id' => (string) Str::uuid(),
    ]);
    $phoneRes->assertValidRequest()->assertStatus(201);
    assertMatchesOpenApiCallPayload($phoneRes->json());
    expect($phoneRes->json('customer_id'))->toBeNull()
        ->and($phoneRes->json('lead_id'))->toBeNull()
        ->and($phoneRes->json('counterparty_phone_masked'))->toBe('+91 98••• ••234');

    Queue::assertPushed(StartPlivoCall::class, 3);
});

it('rejects missing, multiple, invalid, unauthorized, and cross-branch call targets without dispatching jobs', function () {
    Queue::fake();

    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();
    $empA1 = User::factory()->employee()->create(['branch_id' => $branchA->id]);
    $empA2 = User::factory()->employee()->create(['branch_id' => $branchA->id]);
    $empB = User::factory()->employee()->create(['branch_id' => $branchB->id]);

    $leadA2 = Lead::factory()->create(['branch_id' => $branchA->id, 'assigned_to' => $empA2->id]);
    $fuA2 = FollowUp::factory()->create(['branch_id' => $branchA->id, 'assigned_to' => $empA2->id]);
    $leadB = Lead::factory()->create(['branch_id' => $branchB->id, 'assigned_to' => $empB->id]);

    Sanctum::actingAs($empA1);

    // Missing target
    $this->postJson('/api/v1/calls', [
        'client_request_id' => (string) Str::uuid(),
    ])->assertValidResponse(422)->assertJsonPath('error.code', 'VALIDATION_FAILED');

    // Multiple targets
    $this->postJson('/api/v1/calls', [
        'lead_id' => (string) $leadA2->id,
        'phone' => '+919876543210',
        'client_request_id' => (string) Str::uuid(),
    ])->assertValidResponse(422)->assertJsonPath('error.code', 'VALIDATION_FAILED');

    // Invalid E.164 phone
    $this->postJson('/api/v1/calls', [
        'phone' => '9876543210',
        'client_request_id' => (string) Str::uuid(),
    ])->assertValidResponse(422)->assertJsonPath('error.code', 'VALIDATION_FAILED');

    // Unauthorized same-branch lead & follow-up -> 403
    $this->postJson('/api/v1/calls', [
        'lead_id' => (string) $leadA2->id,
        'client_request_id' => (string) Str::uuid(),
    ])->assertValidResponse(403)->assertJsonPath('error.code', 'FORBIDDEN');

    $this->postJson('/api/v1/calls', [
        'follow_up_id' => (string) $fuA2->id,
        'client_request_id' => (string) Str::uuid(),
    ])->assertValidResponse(403)->assertJsonPath('error.code', 'FORBIDDEN');

    // Cross-branch lead -> 404
    $this->postJson('/api/v1/calls', [
        'lead_id' => (string) $leadB->id,
        'client_request_id' => (string) Str::uuid(),
    ])->assertStatus(404)->assertJsonPath('error.code', 'NOT_FOUND');

    Queue::assertNothingPushed();
});

it('returns HTTP 200 for idempotent retries without creating duplicate calls or dispatching duplicate jobs', function () {
    Queue::fake();

    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create(['branch_id' => $branch->id]);
    $lead = Lead::factory()->create(['branch_id' => $branch->id, 'assigned_to' => $emp->id]);
    $requestId = (string) Str::uuid();

    Sanctum::actingAs($emp);

    $first = $this->postJson('/api/v1/calls', [
        'lead_id' => (string) $lead->id,
        'client_request_id' => $requestId,
    ]);
    $first->assertValidRequest()->assertStatus(201);

    // Retry with same client_request_id returns 200 with exact same call ID even while call is active
    $retry = $this->postJson('/api/v1/calls', [
        'lead_id' => (string) $lead->id,
        'client_request_id' => $requestId,
    ]);
    $retry->assertValidRequest()->assertStatus(200);
    expect($retry->json('id'))->toBe($first->json('id'));

    expect(Call::count())->toBe(1);
    Queue::assertPushed(StartPlivoCall::class, 1);
});

it('returns 409 EMPLOYEE_BUSY and 409 DISPOSITION_REQUIRED with pending_call_id', function () {
    Queue::fake();

    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create(['branch_id' => $branch->id]);

    Sanctum::actingAs($emp);

    // Active call blocks new request with 409 EMPLOYEE_BUSY
    $active = Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $emp->id,
        'status' => CallStatus::Connecting,
    ]);

    $this->postJson('/api/v1/calls', [
        'phone' => '+919876543210',
        'client_request_id' => (string) Str::uuid(),
    ])->assertValidResponse(409)->assertJsonPath('error.code', 'EMPLOYEE_BUSY');

    // Ended call with pending disposition blocks with 409 DISPOSITION_REQUIRED + pending_call_id
    $active->update([
        'status' => CallStatus::Ended,
        'disposition_required' => true,
        'disposition_saved_at' => null,
    ]);

    $this->postJson('/api/v1/calls', [
        'phone' => '+919876543210',
        'client_request_id' => (string) Str::uuid(),
    ])->assertValidResponse(409)
        ->assertJsonPath('error.code', 'DISPOSITION_REQUIRED')
        ->assertJsonPath('error.details.pending_call_id', (string) $active->id);

    Queue::assertNothingPushed();
});

it('prevents duplicate provider initiation in StartPlivoCall job using a fake PlivoClient', function () {
    $invocations = 0;
    $fakePlivo = new class($invocations) implements PlivoClient
    {
        public function __construct(public int &$count) {}

        public function initiateOutboundCall(Call $call, string $employeePhone, string $customerPhone): ?string
        {
            $this->count++;

            return 'fake-plivo-uuid-'.$call->id;
        }
    };

    $this->app->instance(PlivoClient::class, $fakePlivo);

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
        'employee_leg_uuid' => null,
    ]);

    // Execute job twice -> fake PlivoClient called only once!
    (new StartPlivoCall($call->id))->handle($fakePlivo);
    (new StartPlivoCall($call->id))->handle($fakePlivo);

    expect($invocations)->toBe(1)
        ->and($call->fresh()->provider_request_uuid)->toBe('fake-plivo-uuid-'.$call->id)
        ->and($call->fresh()->employee_leg_uuid)->toBeNull()
        ->and($call->fresh()->status)->toBe(CallStatus::Connecting);
});

it('does not dispatch StartPlivoCall when the reservation transaction rolls back', function () {
    Queue::fake();

    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create(['branch_id' => $branch->id]);

    Sanctum::actingAs($emp);

    Call::creating(function () {
        throw new RuntimeException('Simulated reservation insert failure');
    });

    try {
        $this->postJson('/api/v1/calls', [
            'phone' => '+919876543210',
            'client_request_id' => (string) Str::uuid(),
        ])->assertStatus(500)->assertJsonPath('error.code', 'SERVER_ERROR');
    } finally {
        Call::flushEventListeners();
    }

    expect(Call::count())->toBe(0);
    Queue::assertNothingPushed();
});

it('reproduces the Spectator v3.0.4 allOf nullable limitation on Call.disposition without skipping request validation', function () {
    Queue::fake();

    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create(['branch_id' => $branch->id]);
    Sanctum::actingAs($emp);

    $res = $this->postJson('/api/v1/calls', [
        'phone' => '+919876543210',
        'client_request_id' => (string) Str::uuid(),
    ]);

    $res->assertValidRequest()->assertStatus(201);
    assertMatchesOpenApiCallPayload($res->json());

    // Confirm Spectator v3.0.4 throws ResponseValidationException specifically on Call.disposition allOf+nullable
    expect(fn () => $res->assertValidResponse(201))
        ->toThrow(ErrorException::class, 'The properties must match schema: disposition');
});
