<?php

use App\Enums\CallDirection;
use App\Enums\CallStatus;
use App\Enums\Disposition;
use App\Exceptions\DispositionRequired;
use App\Exceptions\EmployeeBusy;
use App\Models\Branch;
use App\Models\Call;
use App\Models\Customer;
use App\Models\Recording;
use App\Models\User;
use App\Services\SaveCallDisposition;
use App\Services\WebOutboundCallEntryPoint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spectator\Spectator;

uses(RefreshDatabase::class);

beforeEach(function () {
    Spectator::using('openapi.yaml');
});

it('lists calls with pagination, pending disposition filter, policy isolation, and constant query count', function () {
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();
    $emp1 = User::factory()->employee()->create(['branch_id' => $branchA->id]);
    $emp2 = User::factory()->employee()->create(['branch_id' => $branchA->id]);
    $empB = User::factory()->employee()->create(['branch_id' => $branchB->id]);

    $customer = Customer::factory()->create(['branch_id' => $branchA->id, 'phone' => '+919876543210']);

    $pendingCall = Call::factory()->create([
        'branch_id' => $branchA->id,
        'employee_id' => $emp1->id,
        'customer_id' => $customer->id,
        'counterparty_phone' => '+919876543210',
        'employee_leg_uuid' => 'secret-leg-uuid-1',
        'customer_leg_uuid' => 'secret-leg-uuid-2',
        'status' => CallStatus::Ended,
        'disposition_required' => true,
        'disposition_saved_at' => null,
        'created_at' => now()->subMinutes(5),
    ]);
    Recording::factory()->create([
        'branch_id' => $branchA->id,
        'call_id' => $pendingCall->id,
        'storage_key' => 'recordings/secret.mp3',
    ]);

    $completedCall = Call::factory()->create([
        'branch_id' => $branchA->id,
        'employee_id' => $emp1->id,
        'customer_id' => $customer->id,
        'status' => CallStatus::Ended,
        'disposition_required' => true,
        'disposition' => Disposition::Interested,
        'disposition_saved_at' => now()->subMinute(),
        'created_at' => now()->subMinutes(2),
    ]);

    // Same-branch colleague & cross-branch calls must be excluded
    $colleagueCall = Call::factory()->create(['branch_id' => $branchA->id, 'employee_id' => $emp2->id]);
    $branchBCall = Call::factory()->create(['branch_id' => $branchB->id, 'employee_id' => $empB->id]);

    Sanctum::actingAs($emp1);

    // Paginated list (limit=1)
    $page1 = $this->getJson('/api/v1/calls?limit=1')->assertValidRequest()->assertStatus(200);
    expect(collect($page1->json('data'))->pluck('id')->all())->toBe([(string) $completedCall->id])
        ->and($page1->json('next_cursor'))->not->toBeNull();

    $page2 = $this->getJson('/api/v1/calls?limit=1&cursor='.urlencode($page1->json('next_cursor')))->assertStatus(200);
    expect(collect($page2->json('data'))->pluck('id')->all())->toBe([(string) $pendingCall->id])
        ->and($page2->json('next_cursor'))->toBeNull();

    // Pending filter
    $pendingRes = $this->getJson('/api/v1/calls?disposition=pending')->assertValidRequest()->assertStatus(200);
    expect(collect($pendingRes->json('data'))->pluck('id')->all())->toBe([(string) $pendingCall->id]);

    // Direct call detail + sensitive field checks
    $detail = $this->getJson("/api/v1/calls/{$pendingCall->id}")->assertValidRequest()->assertStatus(200);
    expect($detail->getContent())
        ->not->toContain('secret-leg-uuid-1')
        ->not->toContain('secret-leg-uuid-2')
        ->not->toContain('recordings/secret.mp3')
        ->not->toContain('+919876543210');

    // Unauthorized same-branch and cross-branch detail
    $this->getJson("/api/v1/calls/{$colleagueCall->id}")->assertValidResponse(403);
    $this->getJson("/api/v1/calls/{$branchBCall->id}")->assertValidResponse(404);

    // Constant query count (N=2 vs N=17)
    DB::flushQueryLog();
    DB::enableQueryLog();
    $this->getJson('/api/v1/calls?limit=50')->assertStatus(200);
    $smallQueries = count(DB::getQueryLog());
    DB::disableQueryLog();

    Call::factory()->count(15)->create([
        'branch_id' => $branchA->id,
        'employee_id' => $emp1->id,
        'customer_id' => $customer->id,
    ]);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $this->getJson('/api/v1/calls?limit=50')->assertStatus(200);
    $largeQueries = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($largeQueries)->toBeLessThanOrEqual(4)
        ->and($largeQueries)->toBe($smallQueries);
});

it('enforces cross-client blocking, idempotent retries, and disposition unlocking across mobile and web entry points', function () {
    Queue::fake();

    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create(['branch_id' => $branch->id]);
    $webEntry = app(WebOutboundCallEntryPoint::class);

    Sanctum::actingAs($emp);

    // 1. Mobile reserves a call -> web sees EMPLOYEE_BUSY
    $clientRequestId = (string) Str::uuid();
    $mobileRes = $this->postJson('/api/v1/calls', [
        'phone' => '+919876543210',
        'client_request_id' => $clientRequestId,
    ])->assertStatus(201);

    expect(fn () => $webEntry->startCall($emp, (string) Str::uuid(), phone: '+919876543210'))
        ->toThrow(EmployeeBusy::class);

    // 2. Lost-response retry with same client_request_id across web entry returns the original call
    $retryResult = $webEntry->startCall($emp, $clientRequestId, phone: '+919876543210');
    expect($retryResult['created'])->toBeFalse()
        ->and((string) $retryResult['call']->id)->toBe($mobileRes->json('id'));

    // 3. Call ends needing disposition -> blocks BOTH mobile and web (survives app close / new requests)
    $call = Call::findOrFail($mobileRes->json('id'));
    $call->update([
        'direction' => CallDirection::Outbound,
        'status' => CallStatus::Ended,
        'disposition_required' => true,
        'disposition_saved_at' => null,
    ]);

    $this->postJson('/api/v1/calls', [
        'phone' => '+919876543210',
        'client_request_id' => (string) Str::uuid(),
    ])->assertValidResponse(409)
        ->assertJsonPath('error.code', 'DISPOSITION_REQUIRED')
        ->assertJsonPath('error.details.pending_call_id', (string) $call->id);

    expect(fn () => $webEntry->startCall($emp, (string) Str::uuid(), phone: '+919876543210'))
        ->toThrow(DispositionRequired::class);

    // 4. Saving disposition unlocks BOTH mobile and web entry points
    app(SaveCallDisposition::class)->execute($call, $emp, Disposition::Interested, 'Unlocked');

    $webUnlock = $webEntry->startCall($emp, (string) Str::uuid(), phone: '+919876543211');
    expect($webUnlock['created'])->toBeTrue();
});
