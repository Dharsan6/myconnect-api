<?php

use App\Enums\FollowUpReason;
use App\Enums\FollowUpStatus;
use App\Enums\InteractionType;
use App\Events\FollowUpChanged;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\FollowUp;
use App\Models\Interaction;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Spectator\Spectator;

uses(RefreshDatabase::class);

beforeEach(function () {
    Spectator::using('openapi.yaml');
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

it('completes a follow-up idempotently inside a transaction, records an interaction, and ignores protected fields', function () {
    $now = CarbonImmutable::create(2026, 12, 9, 10, 0, 0, 'UTC');
    CarbonImmutable::setTestNow($now);
    Event::fake([FollowUpChanged::class]);

    $branch = Branch::factory()->create();
    $otherBranch = Branch::factory()->create();
    $emp = User::factory()->employee()->create(['branch_id' => $branch->id]);
    $otherEmp = User::factory()->employee()->create(['branch_id' => $branch->id]);
    $customer = Customer::factory()->create(['branch_id' => $branch->id]);

    $followUp = FollowUp::factory()->create([
        'branch_id' => $branch->id,
        'assigned_to' => $emp->id,
        'customer_id' => $customer->id,
        'status' => FollowUpStatus::Scheduled,
        'due_at' => $now->addHour(),
    ]);

    Sanctum::actingAs($emp);

    $res = $this->patchJson("/api/v1/follow-ups/{$followUp->id}", [
        'action' => 'complete',
        'notes' => 'Spoke and closed',
        'assigned_to' => $otherEmp->id,
        'branch_id' => $otherBranch->id,
    ]);

    $res->assertValidRequest()
        ->assertValidResponse(200)
        ->assertJsonPath('status', 'completed')
        ->assertJsonPath('notes', 'Spoke and closed');

    $followUp->refresh();
    expect($followUp->status)->toBe(FollowUpStatus::Completed)
        ->and($followUp->completed_at)->not->toBeNull()
        ->and($followUp->assigned_to)->toBe($emp->id)
        ->and($followUp->branch_id)->toBe($branch->id)
        ->and(Interaction::where('follow_up_id', $followUp->id)->count())->toBe(1);

    $interaction = Interaction::where('follow_up_id', $followUp->id)->first();
    expect($interaction->type)->toBe(InteractionType::FollowUp)
        ->and($interaction->customer_id)->toBe($customer->id);

    $firstCompletedAt = $followUp->completed_at->toIso8601String();

    // Repeated completion request must not duplicate interaction or overwrite completed_at
    CarbonImmutable::setTestNow($now->addMinutes(10));
    $this->patchJson("/api/v1/follow-ups/{$followUp->id}", [
        'action' => 'complete',
        'notes' => 'Duplicate tap',
    ])->assertValidResponse(200)
        ->assertJsonPath('status', 'completed');

    $followUp->refresh();
    expect(Interaction::where('follow_up_id', $followUp->id)->count())->toBe(1)
        ->and($followUp->completed_at->toIso8601String())->toBe($firstCompletedAt);

    Event::assertDispatchedTimes(FollowUpChanged::class, 1);
});

it('reschedules a follow-up, records an interaction, and rejects invalid transitions or due_at', function () {
    $now = CarbonImmutable::create(2026, 12, 9, 10, 0, 0, 'UTC');
    CarbonImmutable::setTestNow($now);

    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create(['branch_id' => $branch->id]);
    $customer = Customer::factory()->create(['branch_id' => $branch->id]);

    $followUp = FollowUp::factory()->create([
        'branch_id' => $branch->id,
        'assigned_to' => $emp->id,
        'customer_id' => $customer->id,
        'status' => FollowUpStatus::Scheduled,
        'due_at' => $now->subHour(),
    ]);

    Sanctum::actingAs($emp);

    // Missing due_at rejected
    $this->patchJson("/api/v1/follow-ups/{$followUp->id}", [
        'action' => 'reschedule',
    ])->assertValidResponse(422)->assertJsonPath('error.code', 'VALIDATION_FAILED');

    // Past due_at rejected
    $this->patchJson("/api/v1/follow-ups/{$followUp->id}", [
        'action' => 'reschedule',
        'due_at' => $now->subMinutes(5)->toIso8601ZuluString(),
    ])->assertValidResponse(422)->assertJsonPath('error.code', 'VALIDATION_FAILED');

    // Invalid action rejected
    $this->patchJson("/api/v1/follow-ups/{$followUp->id}", [
        'action' => 'delete',
    ])->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION_FAILED');

    $newDue = $now->addDay();
    $res = $this->patchJson("/api/v1/follow-ups/{$followUp->id}", [
        'action' => 'reschedule',
        'due_at' => $newDue->toIso8601ZuluString(),
        'notes' => 'Customer requested tomorrow',
    ]);

    $res->assertValidRequest()
        ->assertValidResponse(200)
        ->assertJsonPath('status', 'rescheduled')
        ->assertJsonPath('due_at', $newDue->format('Y-m-d\TH:i:s\Z'));

    expect(Interaction::where('follow_up_id', $followUp->id)->count())->toBe(1);

    // Completed follow-up cannot be rescheduled
    $this->patchJson("/api/v1/follow-ups/{$followUp->id}", ['action' => 'complete'])->assertValidResponse(200);
    $this->patchJson("/api/v1/follow-ups/{$followUp->id}", [
        'action' => 'reschedule',
        'due_at' => $now->addDays(2)->toIso8601ZuluString(),
    ])->assertValidResponse(422)->assertJsonPath('error.code', 'VALIDATION_FAILED');
});

it('handles unmatched-caller follow-ups safely without inventing a customer and rolls back on DB failure', function () {
    $now = CarbonImmutable::create(2026, 12, 9, 10, 0, 0, 'UTC');
    CarbonImmutable::setTestNow($now);

    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create(['branch_id' => $branch->id]);

    $unmatched = FollowUp::factory()->create([
        'branch_id' => $branch->id,
        'assigned_to' => $emp->id,
        'customer_id' => null,
        'lead_id' => null,
        'callback_phone' => '+919876543210',
        'reason' => FollowUpReason::MissedCall,
        'status' => FollowUpStatus::Scheduled,
        'due_at' => $now->subHour(),
    ]);

    Sanctum::actingAs($emp);

    $this->patchJson("/api/v1/follow-ups/{$unmatched->id}", [
        'action' => 'complete',
        'notes' => 'Called back unknown caller',
    ])->assertValidRequest()
        ->assertValidResponse(200)
        ->assertJsonPath('status', 'completed')
        ->assertJsonPath('customer_id', null);

    expect($unmatched->fresh()->completed_at)->not->toBeNull()
        ->and(Customer::count())->toBe(0)
        ->and(Interaction::where('follow_up_id', $unmatched->id)->whereNull('customer_id')->count())->toBe(1);

    // Simulate failure during Interaction creation inside transaction -> follow_up status rolls back!
    $customer = Customer::factory()->create(['branch_id' => $branch->id]);
    $txFollowUp = FollowUp::factory()->create([
        'branch_id' => $branch->id,
        'assigned_to' => $emp->id,
        'customer_id' => $customer->id,
        'status' => FollowUpStatus::Scheduled,
        'due_at' => $now->addHour(),
    ]);

    Interaction::creating(function () {
        throw new RuntimeException('Simulated DB interaction insert failure');
    });

    try {
        $this->patchJson("/api/v1/follow-ups/{$txFollowUp->id}", [
            'action' => 'complete',
        ])->assertStatus(500)->assertJsonPath('error.code', 'SERVER_ERROR');
    } finally {
        Interaction::flushEventListeners();
    }

    $txFollowUp->refresh();
    expect($txFollowUp->status)->toBe(FollowUpStatus::Scheduled)
        ->and($txFollowUp->completed_at)->toBeNull();
});

it('rejects unauthorized same-branch and cross-branch follow-up updates', function () {
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();
    $empA1 = User::factory()->employee()->create(['branch_id' => $branchA->id]);
    $empA2 = User::factory()->employee()->create(['branch_id' => $branchA->id]);
    $empB = User::factory()->employee()->create(['branch_id' => $branchB->id]);

    $fuA2 = FollowUp::factory()->create(['branch_id' => $branchA->id, 'assigned_to' => $empA2->id]);
    $fuB = FollowUp::factory()->create(['branch_id' => $branchB->id, 'assigned_to' => $empB->id]);

    Sanctum::actingAs($empA1);

    $this->patchJson("/api/v1/follow-ups/{$fuA2->id}", ['action' => 'complete'])
        ->assertValidResponse(403)
        ->assertJsonPath('error.code', 'FORBIDDEN');

    $this->patchJson("/api/v1/follow-ups/{$fuB->id}", ['action' => 'complete'])
        ->assertStatus(404)
        ->assertJsonPath('error.code', 'NOT_FOUND');
});
