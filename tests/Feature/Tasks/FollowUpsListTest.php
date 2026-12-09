<?php

use App\Enums\FollowUpReason;
use App\Enums\FollowUpStatus;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\FollowUp;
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

it('lists authorized follow-ups sorted by due_at asc with cursor pagination, status filter, and server-side overdue', function () {
    $now = CarbonImmutable::create(2026, 12, 9, 10, 0, 0, 'UTC');
    CarbonImmutable::setTestNow($now);

    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();
    $emp = User::factory()->employee()->create(['branch_id' => $branchA->id]);
    $colleague = User::factory()->employee()->create(['branch_id' => $branchA->id]);
    $empB = User::factory()->employee()->create(['branch_id' => $branchB->id]);

    $customer = Customer::factory()->create(['branch_id' => $branchA->id, 'name' => 'Sneha Rao', 'phone' => '+919876543210']);

    $fOverdue = FollowUp::factory()->create([
        'branch_id' => $branchA->id,
        'assigned_to' => $emp->id,
        'customer_id' => $customer->id,
        'status' => FollowUpStatus::Scheduled,
        'due_at' => $now->subHour(),
    ]);
    $fScheduled1 = FollowUp::factory()->create([
        'branch_id' => $branchA->id,
        'assigned_to' => $emp->id,
        'customer_id' => null,
        'lead_id' => null,
        'callback_phone' => '+919811122233',
        'reason' => FollowUpReason::MissedCall,
        'status' => FollowUpStatus::Scheduled,
        'due_at' => $now->addHour(),
    ]);
    $fScheduled2 = FollowUp::factory()->create([
        'branch_id' => $branchA->id,
        'assigned_to' => $emp->id,
        'status' => FollowUpStatus::Rescheduled,
        'due_at' => $now->addHours(2),
    ]);
    $fCompleted = FollowUp::factory()->create([
        'branch_id' => $branchA->id,
        'assigned_to' => $emp->id,
        'status' => FollowUpStatus::Completed,
        'due_at' => $now->subHours(3),
        'completed_at' => $now->subHours(2),
    ]);

    // Same-branch colleague and cross-branch records excluded
    FollowUp::factory()->create(['branch_id' => $branchA->id, 'assigned_to' => $colleague->id, 'due_at' => $now->addMinutes(30)]);
    FollowUp::factory()->create(['branch_id' => $branchB->id, 'assigned_to' => $empB->id, 'due_at' => $now->addMinutes(30)]);

    Sanctum::actingAs($emp);

    // Full list cursor pagination (limit=2 -> 2 pages)
    $page1 = $this->getJson('/api/v1/follow-ups?limit=2')->assertValidResponse(200);
    expect(collect($page1->json('data'))->pluck('id')->all())->toBe([
        (string) $fCompleted->id,
        (string) $fOverdue->id,
    ])->and($page1->json('data.0.status'))->toBe('completed')
        ->and($page1->json('data.1.status'))->toBe('overdue');

    $page2 = $this->getJson('/api/v1/follow-ups?limit=2&cursor='.urlencode($page1->json('next_cursor')))
        ->assertValidResponse(200);
    expect(collect($page2->json('data'))->pluck('id')->all())->toBe([
        (string) $fScheduled1->id,
        (string) $fScheduled2->id,
    ])->and($page2->json('data.0.customer_id'))->toBeNull()
        ->and($page2->json('data.0.lead_id'))->toBeNull()
        ->and($page2->json('data.0.callback_phone_masked'))->toBe('+91 98••• ••233')
        ->and($page2->json('next_cursor'))->toBeNull();

    // Status filters
    $overdueList = $this->getJson('/api/v1/follow-ups?status=overdue')->assertValidResponse(200);
    expect(collect($overdueList->json('data'))->pluck('id')->all())->toBe([(string) $fOverdue->id]);

    $scheduledList = $this->getJson('/api/v1/follow-ups?status=scheduled')->assertValidResponse(200);
    expect(collect($scheduledList->json('data'))->pluck('id')->all())->toBe([(string) $fScheduled1->id]);

    $completedList = $this->getJson('/api/v1/follow-ups?status=completed')->assertValidResponse(200);
    expect(collect($completedList->json('data'))->pluck('id')->all())->toBe([(string) $fCompleted->id]);

    // Invalid filter rejected
    $this->getJson('/api/v1/follow-ups?status=bad_status')
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'VALIDATION_FAILED');
});

it('executes constant query count on GET /follow-ups without N+1 queries', function () {
    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create(['branch_id' => $branch->id]);

    FollowUp::factory()->count(2)->create([
        'branch_id' => $branch->id,
        'assigned_to' => $emp->id,
        'customer_id' => Customer::factory()->create(['branch_id' => $branch->id])->id,
    ]);

    Sanctum::actingAs($emp);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $this->getJson('/api/v1/follow-ups?limit=50')->assertValidResponse(200);
    $smallCount = count(DB::getQueryLog());
    DB::disableQueryLog();

    FollowUp::factory()->count(15)->create([
        'branch_id' => $branch->id,
        'assigned_to' => $emp->id,
        'customer_id' => Customer::factory()->create(['branch_id' => $branch->id])->id,
    ]);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $this->getJson('/api/v1/follow-ups?limit=50')->assertValidResponse(200);
    $largeCount = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($largeCount)->toBeLessThanOrEqual(4)
        ->and($largeCount)->toBe($smallCount);
});
