<?php

use App\Enums\CallDirection;
use App\Enums\CallStatus;
use App\Enums\Disposition;
use App\Enums\InteractionType;
use App\Jobs\StartPlivoCall;
use App\Models\Branch;
use App\Models\Call;
use App\Models\Customer;
use App\Models\Interaction;
use App\Models\Lead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['myconnect.web_demo_enabled' => true]);
});

it('Scenario A & B: blocks both mobile and internal web entry points on pending disposition and unlocks both after disposition', function () {
    Queue::fake();

    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create([
        'branch_id' => $branch->id,
        'registered_phone' => '+919000000101',
    ]);
    $customer = Customer::factory()->create(['branch_id' => $branch->id, 'phone' => '+919876543210']);
    $lead = Lead::factory()->create(['branch_id' => $branch->id, 'customer_id' => $customer->id, 'assigned_to' => $emp->id]);

    $pendingCall = Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $emp->id,
        'lead_id' => $lead->id,
        'customer_id' => $customer->id,
        'direction' => CallDirection::Outbound,
        'status' => CallStatus::Ended,
        'disposition_required' => true,
        'disposition_saved_at' => null,
    ]);

    Sanctum::actingAs($emp);

    // Mobile attempt blocked with 409 DISPOSITION_REQUIRED
    $this->postJson('/api/v1/calls', [
        'lead_id' => (string) $lead->id,
        'client_request_id' => (string) Str::uuid(),
    ])->assertStatus(409)
        ->assertJsonPath('error.code', 'DISPOSITION_REQUIRED')
        ->assertJsonPath('error.details.pending_call_id', (string) $pendingCall->id);

    // Web entry point blocked with exact same 409 DISPOSITION_REQUIRED and pending_call_id
    $this->postJson('/internal/web/calls', [
        'lead_id' => (string) $lead->id,
        'client_request_id' => (string) Str::uuid(),
    ])->assertStatus(409)
        ->assertJsonPath('error.code', 'DISPOSITION_REQUIRED')
        ->assertJsonPath('error.details.pending_call_id', (string) $pendingCall->id);

    expect(Call::count())->toBe(1);
    Queue::assertNothingPushed();

    // Submit valid disposition from mobile endpoint
    $this->putJson("/api/v1/calls/{$pendingCall->id}/disposition", [
        'disposition' => Disposition::Interested->value,
        'notes' => 'Requested pricing sheet.',
    ])->assertOk()
        ->assertJsonPath('disposition', 'interested')
        ->assertJsonPath('disposition_required', false);

    expect(Interaction::where('call_id', $pendingCall->id)->where('type', InteractionType::Call)->count())->toBe(1);
    $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('pending_call_id', null);
    $this->getJson('/api/v1/me/today')->assertOk()->assertJsonPath('pending_outcome', null);

    // Web reservation now succeeds with HTTP 201
    $webRes = $this->postJson('/internal/web/calls', [
        'lead_id' => (string) $lead->id,
        'client_request_id' => (string) Str::uuid(),
    ]);
    $webRes->assertStatus(201)
        ->assertJsonPath('status', 'reserved')
        ->assertJsonPath('lead_id', (string) $lead->id);

    expect(Call::count())->toBe(2);
    Queue::assertPushed(StartPlivoCall::class, 1);
});

it('Scenario C: handles lost response and cross-client idempotent retries in both directions', function () {
    Queue::fake();

    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create([
        'branch_id' => $branch->id,
        'registered_phone' => '+919000000101',
    ]);
    $lead = Lead::factory()->create(['branch_id' => $branch->id, 'assigned_to' => $emp->id]);

    Sanctum::actingAs($emp);

    // Direction 1: Mobile creates (201) -> lost response -> Web retries with same client_request_id (200)
    $reqId1 = (string) Str::uuid();
    $mobileFirst = $this->postJson('/api/v1/calls', [
        'lead_id' => (string) $lead->id,
        'client_request_id' => $reqId1,
    ])->assertStatus(201);

    $webRetry = $this->postJson('/internal/web/calls', [
        'lead_id' => (string) $lead->id,
        'client_request_id' => $reqId1,
    ])->assertStatus(200);

    expect($webRetry->json('id'))->toBe($mobileFirst->json('id'))
        ->and(Call::count())->toBe(1);
    Queue::assertPushed(StartPlivoCall::class, 1);

    // End first call cleanly
    Call::whereKey($mobileFirst->json('id'))->update(['status' => CallStatus::Ended]);

    // Direction 2: Web creates (201) -> lost response -> Mobile retries with same client_request_id (200)
    $reqId2 = (string) Str::uuid();
    $webFirst = $this->postJson('/internal/web/calls', [
        'phone' => '+919876543210',
        'client_request_id' => $reqId2,
    ])->assertStatus(201);

    $mobileRetry = $this->postJson('/api/v1/calls', [
        'phone' => '+919876543210',
        'client_request_id' => $reqId2,
    ])->assertStatus(200);

    expect($mobileRetry->json('id'))->toBe($webFirst->json('id'))
        ->and(Call::count())->toBe(2);
    Queue::assertPushed(StartPlivoCall::class, 2);
});

it('Scenario E: enforces authorization, branch isolation, logout persistence, and environment gating on web entry point', function () {
    Queue::fake();

    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();

    $empA1 = User::factory()->employee()->create(['branch_id' => $branchA->id, 'registered_phone' => '+919000000101']);
    $empA2 = User::factory()->employee()->create(['branch_id' => $branchA->id, 'registered_phone' => '+919000000102']);
    $empB = User::factory()->employee()->create(['branch_id' => $branchB->id, 'registered_phone' => '+919000000201']);

    $leadA2 = Lead::factory()->create(['branch_id' => $branchA->id, 'assigned_to' => $empA2->id]);
    $leadB = Lead::factory()->create(['branch_id' => $branchB->id, 'assigned_to' => $empB->id]);

    // Unauthenticated rejected
    $this->postJson('/internal/web/calls', [
        'phone' => '+919876543210',
        'client_request_id' => (string) Str::uuid(),
    ])->assertStatus(401);

    $token = $empA1->createToken('mobile-device')->plainTextToken;

    // Cross-branch and unassigned same-branch targets rejected; client employee_id override ignored
    $this->withToken($token)->postJson('/internal/web/calls', [
        'lead_id' => (string) $leadA2->id,
        'client_request_id' => (string) Str::uuid(),
        'employee_id' => (string) $empA2->id,
    ])->assertStatus(403);

    $this->withToken($token)->postJson('/internal/web/calls', [
        'lead_id' => (string) $leadB->id,
        'client_request_id' => (string) Str::uuid(),
    ])->assertStatus(404);

    // Pending disposition persists across logout and re-authentication
    $pendingCall = Call::factory()->create([
        'branch_id' => $branchA->id,
        'employee_id' => $empA1->id,
        'status' => CallStatus::Ended,
        'disposition_required' => true,
        'disposition_saved_at' => null,
    ]);

    $this->withToken($token)->postJson('/api/v1/auth/logout')->assertNoContent();

    // Reset Sanctum auth cache and issue fresh login token
    app('auth')->forgetGuards();
    $newToken = $empA1->createToken('web-session')->plainTextToken;

    $this->withToken($newToken)->getJson('/api/v1/me')
        ->assertOk()
        ->assertJsonPath('pending_call_id', (string) $pendingCall->id);

    $this->withToken($newToken)->postJson('/internal/web/calls', [
        'phone' => '+919876543210',
        'client_request_id' => (string) Str::uuid(),
    ])->assertStatus(409)
        ->assertJsonPath('error.code', 'DISPOSITION_REQUIRED')
        ->assertJsonPath('error.details.pending_call_id', (string) $pendingCall->id);

    // Disabled by default (when web_demo_enabled=false)
    config(['myconnect.web_demo_enabled' => false]);
    $this->withToken($newToken)->postJson('/internal/web/calls', [
        'phone' => '+919876543210',
        'client_request_id' => (string) Str::uuid(),
    ])->assertStatus(404);

    // Explicitly blocked in production even if config flag is true
    config(['myconnect.web_demo_enabled' => true]);
    app()->detectEnvironment(fn () => 'production');
    $this->withToken($newToken)->postJson('/internal/web/calls', [
        'phone' => '+919876543210',
        'client_request_id' => (string) Str::uuid(),
    ])->assertStatus(404);

    // Restore testing environment before cleanup
    app()->detectEnvironment(fn () => 'testing');
    Queue::assertNothingPushed();
});

it('prepares and cleans up isolated synthetic B7 demo records safely without affecting other records', function () {
    $existingEmp = User::factory()->employee()->create();

    expect(Artisan::call('demo:b7-pending-call'))->toBe(0);
    expect(User::where('email', 'b7.demo@myconnect.test')->exists())->toBeTrue();
    expect(Call::withoutGlobalScopes()->whereNotes('[SIMULATED B7 DEMO CALL - NO PLIVO CALL PLACED]')->count())->toBe(1);

    expect(Artisan::call('demo:b7-pending-call', ['--cleanup' => true]))->toBe(0);
    expect(User::where('email', 'b7.demo@myconnect.test')->exists())->toBeFalse()
        ->and(Call::withoutGlobalScopes()->count())->toBe(0)
        ->and(User::whereKey($existingEmp->id)->exists())->toBeTrue();
});
