<?php

use App\Contracts\PushNotifier;
use App\Enums\Availability;
use App\Enums\CallDirection;
use App\Enums\CallStatus;
use App\Enums\LeadStatus;
use App\Enums\Role;
use App\Events\LeadAssigned;
use App\Jobs\SendPushNotificationJob;
use App\Models\ActivationCode;
use App\Models\Branch;
use App\Models\Call;
use App\Models\Customer;
use App\Models\DeviceToken;
use App\Models\Lead;
use App\Models\Team;
use App\Models\User;
use App\Services\Push\FakePushNotifier;
use Carbon\CarbonImmutable;
use Illuminate\Broadcasting\BroadcastEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

it('assigns a lead via demo:assign-lead, respects branch isolation, and triggers push + broadcast hooks', function () {
    config(['broadcasting.default' => 'reverb']);
    Queue::fake();

    $branchA = Branch::factory()->create(['code' => 'BLR']);
    $branchB = Branch::factory()->create(['code' => 'MUM']);
    $empA = User::factory()->employee()->create(['branch_id' => $branchA->id, 'is_active' => true]);
    $empB = User::factory()->employee()->create(['branch_id' => $branchB->id, 'is_active' => true]);
    $inactiveEmpA = User::factory()->employee()->create(['branch_id' => $branchA->id, 'is_active' => false]);
    $customerA = Customer::factory()->create(['branch_id' => $branchA->id]);

    $leadA = Lead::factory()->create([
        'branch_id' => $branchA->id,
        'customer_id' => $customerA->id,
        'assigned_to' => null,
        'status' => LeadStatus::New,
    ]);

    // Cross-branch assignment must fail without modifying DB
    $this->artisan("demo:assign-lead {$leadA->id} {$empB->id}")->assertExitCode(1);
    expect($leadA->fresh()->assigned_to)->toBeNull();

    // Inactive employee assignment must fail
    $this->artisan("demo:assign-lead {$leadA->id} {$inactiveEmpA->id}")->assertExitCode(1);
    expect($leadA->fresh()->assigned_to)->toBeNull();

    // Same-branch assignment succeeds and dispatches LeadAssigned (broadcast + listener push)
    $this->artisan("demo:assign-lead {$leadA->id} {$empA->id}")->assertExitCode(0);
    expect($leadA->fresh()->assigned_to)->toBe($empA->id);

    $broadcasted = collect(Queue::pushedJobs()[BroadcastEvent::class] ?? [])
        ->filter(fn ($entry) => $entry['job']->event instanceof LeadAssigned);
    expect($broadcasted)->toHaveCount(1);
});

it('creates an employee via demo:create-employee with auto-generated unique extension and hashed activation code', function () {
    $branch = Branch::factory()->create(['code' => 'BLR']);
    Team::factory()->create(['branch_id' => $branch->id]);

    User::factory()->employee()->create([
        'branch_id' => $branch->id,
        'extension' => '100',
    ]);

    // Auto-generates unique extension != 100
    $this->artisan("demo:create-employee {$branch->id} \"Rohan Verma\" +919000000188")
        ->assertExitCode(0);

    $created = User::query()->where('registered_phone', '+919000000188')->first();
    expect($created)->not->toBeNull()
        ->and($created->role)->toBe(Role::Employee)
        ->and($created->branch_id)->toBe($branch->id)
        ->and($created->extension)->not->toBe('100')
        ->and($created->password)->toBeNull()
        ->and($created->availability)->toBe(Availability::Unavailable);

    $code = ActivationCode::query()->where('user_id', $created->id)->first();
    expect($code)->not->toBeNull()
        ->and($code->used_at)->toBeNull()
        ->and($code->expires_at->greaterThan(CarbonImmutable::now('UTC')->addHours(71)))->toBeTrue();

    // Explicit duplicate extension must fail safely
    $this->artisan("demo:create-employee {$branch->id} \"Duplicate Ext\" +919000000189 --extension={$created->extension}")
        ->assertExitCode(1);
});

it('clears pending outcomes via demo:reset-calls without deleting CRM leads or unrelated calls', function () {
    $branch = Branch::factory()->create();
    $emp1 = User::factory()->employee()->create([
        'branch_id' => $branch->id,
        'availability' => Availability::OnACall,
    ]);
    $emp2 = User::factory()->employee()->create(['branch_id' => $branch->id]);

    $pendingCall1 = Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $emp1->id,
        'client_request_id' => 'demo-reset-target-1',
        'direction' => CallDirection::Outbound,
        'status' => CallStatus::Ended,
        'disposition_required' => true,
        'disposition_saved_at' => null,
    ]);

    $otherEmpPending = Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $emp2->id,
        'direction' => CallDirection::Outbound,
        'status' => CallStatus::Ended,
        'disposition_required' => true,
        'disposition_saved_at' => null,
    ]);

    $realPending = Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $emp1->id,
        'client_request_id' => 'real-call-must-remain-unchanged',
        'direction' => CallDirection::Outbound,
        'status' => CallStatus::Ended,
        'disposition_required' => true,
        'disposition_saved_at' => null,
    ]);

    $this->artisan("demo:reset-calls {$emp1->id}")->assertExitCode(0);

    expect($pendingCall1->fresh()->disposition_required)->toBeFalse()
        ->and($pendingCall1->fresh()->disposition_saved_at)->not->toBeNull()
        ->and($realPending->fresh()->disposition_required)->toBeTrue()
        ->and($realPending->fresh()->disposition_saved_at)->toBeNull()
        ->and($emp1->fresh()->availability)->toBe(Availability::Available)
        ->and($otherEmpPending->fresh()->disposition_required)->toBeTrue();
});

it('prepares and cleans up isolated synthetic demo workspace records via demo:prepare', function () {
    $branch = Branch::factory()->create(['code' => 'BLR']);
    Team::factory()->create(['branch_id' => $branch->id]);
    $secondBranch = Branch::factory()->create(['code' => 'MUM']);
    Team::factory()->create(['branch_id' => $secondBranch->id]);

    // Existing non-prep employee must never be deleted during cleanup
    $existingEmp = User::factory()->employee()->create(['branch_id' => $branch->id]);

    $this->artisan("demo:prepare --branch={$branch->id}")->assertExitCode(0);
    $prepUser = User::query()->where('email', 'demo.prep.branch.'.$branch->id.'@myconnect.test')->first();
    expect($prepUser)->not->toBeNull()
        ->and(Call::query()->where('employee_id', $prepUser->id)->pendingOutcome()->count())->toBe(1);

    // Repeating is idempotent
    $this->artisan("demo:prepare --branch={$branch->id}")->assertExitCode(0);
    expect(User::query()->where('email', 'demo.prep.branch.'.$branch->id.'@myconnect.test')->count())->toBe(1);

    // A second branch receives independent synthetic records; the first branch is never moved.
    $this->artisan("demo:prepare --branch={$secondBranch->id}")->assertExitCode(0);
    expect($prepUser->fresh()->branch_id)->toBe($branch->id)
        ->and(User::query()->where('email', 'demo.prep.branch.'.$secondBranch->id.'@myconnect.test')->value('branch_id'))->toBe($secondBranch->id);

    // Cleanup removes ONLY demo-prep records
    $this->artisan('demo:prepare --cleanup')->assertExitCode(0);
    expect(User::query()->where('email', 'demo.prep.branch.'.$branch->id.'@myconnect.test')->first())->toBeNull()
        ->and(User::query()->where('email', 'demo.prep.branch.'.$secondBranch->id.'@myconnect.test')->first())->toBeNull()
        ->and(User::query()->whereKey($existingEmp->id)->first())->not->toBeNull();
});
