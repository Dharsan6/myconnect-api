<?php

use App\Enums\Availability;
use App\Enums\CallDirection;
use App\Enums\CallStatus;
use App\Enums\Disposition;
use App\Models\Branch;
use App\Models\Call;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spectator\Spectator;

uses(RefreshDatabase::class);

beforeEach(function () {
    Spectator::using('openapi.yaml');
});

it('rejects unauthenticated profile requests with JSON 401 UNAUTHENTICATED', function () {
    $this->getJson('/api/v1/me')
        ->assertValidResponse(401)
        ->assertJsonPath('error.code', 'UNAUTHENTICATED');

    // Even without Accept: application/json header, API returns JSON instead of HTML/redirect
    $this->get('/api/v1/me')
        ->assertStatus(401)
        ->assertJsonPath('error.code', 'UNAUTHENTICATED');
});

it('returns employee profile with branch, team, pending_call_id, and no sensitive fields', function () {
    $branch = Branch::factory()->create(['name' => 'Bengaluru South']);
    $team = Team::factory()->create(['branch_id' => $branch->id, 'name' => 'Alpha']);
    $employee = User::factory()->employee()->create([
        'branch_id' => $branch->id,
        'team_id' => $team->id,
        'name' => 'Aarav Kulkarni',
        'extension' => '101',
        'registered_phone' => '+919000000101',
        'availability' => Availability::Available,
    ]);
    $otherEmployee = User::factory()->employee()->create(['branch_id' => $branch->id]);

    // Other employee's pending call must never leak
    Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $otherEmployee->id,
        'status' => CallStatus::Ended,
        'disposition_required' => true,
        'disposition_saved_at' => null,
    ]);

    Sanctum::actingAs($employee);

    $withoutPending = $this->getJson('/api/v1/me');
    $withoutPending->assertValidResponse(200);
    expect($withoutPending->json())->toBe([
        'id' => (string) $employee->id,
        'name' => 'Aarav Kulkarni',
        'role' => 'employee',
        'branch' => ['id' => (string) $branch->id, 'name' => 'Bengaluru South'],
        'team' => ['id' => (string) $team->id, 'name' => 'Alpha'],
        'extension' => '101',
        'availability' => 'available',
        'pending_call_id' => null,
        'registered_phone' => '+919000000101',
    ]);

    expect($withoutPending->json())->not->toHaveKeys(['password', 'remember_token']);

    // Pending call belonging to authenticated employee
    $pendingCall = Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $employee->id,
        'direction' => CallDirection::Outbound,
        'status' => CallStatus::Ended,
        'disposition_required' => true,
        'disposition_saved_at' => null,
    ]);

    $withPending = $this->getJson('/api/v1/me');
    $withPending->assertValidResponse(200)
        ->assertJsonPath('pending_call_id', (string) $pendingCall->id);

    // Once disposition is saved, pending_call_id returns to null
    $pendingCall->update([
        'disposition' => Disposition::Interested,
        'disposition_saved_at' => now(),
    ]);

    $this->getJson('/api/v1/me')
        ->assertValidResponse(200)
        ->assertJsonPath('pending_call_id', null);
});

it('updates availability to available or unavailable and rejects invalid or on_a_call values', function () {
    $branch = Branch::factory()->create();
    $employee = User::factory()->employee()->create([
        'branch_id' => $branch->id,
        'availability' => Availability::Unavailable,
    ]);

    Sanctum::actingAs($employee);

    $this->patchJson('/api/v1/me/availability', ['availability' => 'available'])
        ->assertValidRequest()
        ->assertValidResponse(200)
        ->assertJsonPath('availability', 'available');

    expect($employee->fresh()->availability)->toBe(Availability::Available);

    $this->patchJson('/api/v1/me/availability', ['availability' => 'unavailable'])
        ->assertValidRequest()
        ->assertValidResponse(200)
        ->assertJsonPath('availability', 'unavailable');

    expect($employee->fresh()->availability)->toBe(Availability::Unavailable);

    // Reject client-supplied on_a_call
    $this->patchJson('/api/v1/me/availability', ['availability' => 'on_a_call'])
        ->assertValidResponse(422)
        ->assertJsonPath('error.code', 'VALIDATION_FAILED')
        ->assertJsonStructure(['error' => ['details' => ['fields' => ['availability']]]]);

    // Reject arbitrary invalid string
    $this->patchJson('/api/v1/me/availability', ['availability' => 'coffee_break'])
        ->assertValidResponse(422)
        ->assertJsonPath('error.code', 'VALIDATION_FAILED');
});

it('computes on_a_call dynamically when the employee has an active call', function () {
    $branch = Branch::factory()->create();
    $employee = User::factory()->employee()->create([
        'branch_id' => $branch->id,
        'availability' => Availability::Available,
    ]);

    Sanctum::actingAs($employee);

    $activeCall = Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $employee->id,
        'status' => CallStatus::Connecting,
    ]);

    $this->getJson('/api/v1/me')
        ->assertValidResponse(200)
        ->assertJsonPath('availability', 'on_a_call');

    // Even if client sets unavailable while on an active call, effective availability stays on_a_call
    $this->patchJson('/api/v1/me/availability', ['availability' => 'unavailable'])
        ->assertValidRequest()
        ->assertValidResponse(200)
        ->assertJsonPath('availability', 'on_a_call');

    // Once active call ends, stored preference (unavailable) is reflected
    $activeCall->update(['status' => CallStatus::Ended]);

    $this->getJson('/api/v1/me')
        ->assertValidResponse(200)
        ->assertJsonPath('availability', 'unavailable');
});
