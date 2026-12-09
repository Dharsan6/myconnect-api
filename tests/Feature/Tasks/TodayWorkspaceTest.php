<?php

use App\Enums\CallStatus;
use App\Enums\FollowUpStatus;
use App\Models\Branch;
use App\Models\Call;
use App\Models\Customer;
use App\Models\FollowUp;
use App\Models\Lead;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Spectator\Spectator;

uses(RefreshDatabase::class);

beforeEach(function () {
    Spectator::using('openapi.yaml');
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

it('returns pending_outcome, assigned_leads, callbacks_due_today, and overdue_follow_ups using business timezone', function () {
    // 2026-12-09 14:00:00 IST == 2026-12-09 08:30:00 UTC
    $nowUtc = CarbonImmutable::create(2026, 12, 9, 8, 30, 0, 'UTC');
    CarbonImmutable::setTestNow($nowUtc);

    $branchA = Branch::factory()->create(['timezone' => 'Asia/Kolkata']);
    $branchB = Branch::factory()->create(['timezone' => 'Asia/Kolkata']);

    $emp = User::factory()->employee()->create(['branch_id' => $branchA->id]);
    $colleague = User::factory()->employee()->create(['branch_id' => $branchA->id]);
    $empB = User::factory()->employee()->create(['branch_id' => $branchB->id]);

    $cust = Customer::factory()->create(['branch_id' => $branchA->id, 'phone' => '+919876543210']);
    $ownLead = Lead::factory()->create(['branch_id' => $branchA->id, 'customer_id' => $cust->id, 'assigned_to' => $emp->id]);
    Lead::factory()->create(['branch_id' => $branchA->id, 'assigned_to' => $colleague->id]);
    Lead::factory()->create(['branch_id' => $branchB->id, 'assigned_to' => $empB->id]);

    // Pending outcome call (disposition_required=true, disposition_saved_at=null)
    $pendingCall = Call::factory()->create([
        'branch_id' => $branchA->id,
        'employee_id' => $emp->id,
        'customer_id' => $cust->id,
        'status' => CallStatus::Ended,
        'disposition_required' => true,
        'disposition_saved_at' => null,
    ]);
    // Colleague's pending call must be excluded
    Call::factory()->create([
        'branch_id' => $branchA->id,
        'employee_id' => $colleague->id,
        'status' => CallStatus::Ended,
        'disposition_required' => true,
        'disposition_saved_at' => null,
    ]);

    // Due later today in IST (2026-12-09 22:00 IST == 2026-12-09 16:30 UTC)
    $dueToday = FollowUp::factory()->create([
        'branch_id' => $branchA->id,
        'assigned_to' => $emp->id,
        'customer_id' => $cust->id,
        'status' => FollowUpStatus::Scheduled,
        'due_at' => CarbonImmutable::create(2026, 12, 9, 16, 30, 0, 'UTC'),
    ]);

    // Overdue follow-up (1 hour ago)
    $overdue = FollowUp::factory()->create([
        'branch_id' => $branchA->id,
        'assigned_to' => $emp->id,
        'customer_id' => $cust->id,
        'status' => FollowUpStatus::Scheduled,
        'due_at' => $nowUtc->subHour(),
    ]);

    // Completed follow-up in the past is NOT overdue and NOT due today
    FollowUp::factory()->create([
        'branch_id' => $branchA->id,
        'assigned_to' => $emp->id,
        'status' => FollowUpStatus::Completed,
        'due_at' => $nowUtc->subHours(2),
        'completed_at' => $nowUtc->subHour(),
    ]);

    // Tomorrow in IST (2026-12-10 00:30 IST == 2026-12-09 19:00 UTC) -> NOT due today in IST!
    FollowUp::factory()->create([
        'branch_id' => $branchA->id,
        'assigned_to' => $emp->id,
        'status' => FollowUpStatus::Scheduled,
        'due_at' => CarbonImmutable::create(2026, 12, 9, 19, 0, 0, 'UTC'),
    ]);

    // Colleague and other branch follow-ups excluded
    FollowUp::factory()->create([
        'branch_id' => $branchA->id,
        'assigned_to' => $colleague->id,
        'status' => FollowUpStatus::Scheduled,
        'due_at' => $nowUtc->addHour(),
    ]);
    FollowUp::factory()->create([
        'branch_id' => $branchB->id,
        'assigned_to' => $empB->id,
        'status' => FollowUpStatus::Scheduled,
        'due_at' => $nowUtc->subHour(),
    ]);

    Sanctum::actingAs($emp);

    $res = $this->getJson('/api/v1/me/today')->assertStatus(200);

    $res->assertJsonStructure([
        'pending_outcome' => [
            'id', 'direction', 'status', 'lead_id', 'customer_id',
            'customer_name', 'counterparty_phone_masked', 'started_at',
            'answered_at', 'ended_at', 'duration_seconds',
            'disposition_required', 'notes',
        ],
        'assigned_leads' => [['id', 'customer_id', 'customer_name', 'phone_masked', 'status']],
        'callbacks_due_today' => [['id', 'status', 'due_at', 'reason']],
        'overdue_follow_ups' => [['id', 'status', 'due_at', 'reason']],
    ]);

    expect($res->json('pending_outcome.id'))->toBe((string) $pendingCall->id)
        ->and($res->json('pending_outcome.disposition_required'))->toBeTrue()
        ->and(collect($res->json('assigned_leads'))->pluck('id')->all())->toBe([(string) $ownLead->id])
        ->and(collect($res->json('callbacks_due_today'))->pluck('id')->all())->toBe([(string) $dueToday->id])
        ->and(collect($res->json('overdue_follow_ups'))->pluck('id')->all())->toBe([(string) $overdue->id])
        ->and($res->json('overdue_follow_ups.0.status'))->toBe('overdue');
});

it('returns null pending_outcome and empty arrays on empty workspace', function () {
    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create(['branch_id' => $branch->id]);

    Sanctum::actingAs($emp);

    $res = $this->getJson('/api/v1/me/today')->assertStatus(200);

    expect($res->json())->toBe([
        'pending_outcome' => null,
        'assigned_leads' => [],
        'callbacks_due_today' => [],
        'overdue_follow_ups' => [],
    ]);
});

it('executes constant query count on GET /me/today without N+1 queries', function () {
    $nowUtc = CarbonImmutable::create(2026, 12, 9, 8, 30, 0, 'UTC');
    CarbonImmutable::setTestNow($nowUtc);

    $branch = Branch::factory()->create(['timezone' => 'Asia/Kolkata']);
    $emp = User::factory()->employee()->create(['branch_id' => $branch->id]);

    Lead::factory()->count(2)->create(['branch_id' => $branch->id, 'assigned_to' => $emp->id]);
    FollowUp::factory()->count(2)->create(['branch_id' => $branch->id, 'assigned_to' => $emp->id, 'due_at' => $nowUtc->addHour()]);
    FollowUp::factory()->count(2)->create(['branch_id' => $branch->id, 'assigned_to' => $emp->id, 'due_at' => $nowUtc->subHour()]);

    Sanctum::actingAs($emp);

    $emp->unsetRelation('branch');

    DB::flushQueryLog();
    DB::enableQueryLog();
    $this->getJson('/api/v1/me/today')->assertStatus(200);
    $smallCount = count(DB::getQueryLog());
    DB::disableQueryLog();

    Lead::factory()->count(15)->create(['branch_id' => $branch->id, 'assigned_to' => $emp->id]);
    FollowUp::factory()->count(15)->create(['branch_id' => $branch->id, 'assigned_to' => $emp->id, 'due_at' => $nowUtc->addHour()]);
    FollowUp::factory()->count(15)->create(['branch_id' => $branch->id, 'assigned_to' => $emp->id, 'due_at' => $nowUtc->subHour()]);

    $emp->unsetRelation('branch');

    DB::flushQueryLog();
    DB::enableQueryLog();
    $this->getJson('/api/v1/me/today')->assertStatus(200);
    $largeCount = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($largeCount)->toBeLessThanOrEqual(8)
        ->and($largeCount)->toBe($smallCount);
});
