<?php

use App\Enums\CallDirection;
use App\Enums\CallStatus;
use App\Enums\Disposition;
use App\Enums\FollowUpReason;
use App\Enums\FollowUpStatus;
use App\Enums\InteractionType;
use App\Enums\LeadStatus;
use App\Events\CallUpdated;
use App\Models\Branch;
use App\Models\Call;
use App\Models\Customer;
use App\Models\FollowUp;
use App\Models\Interaction;
use App\Models\Lead;
use App\Models\User;
use App\Services\ActivityMetrics;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spectator\Spectator;

uses(RefreshDatabase::class);

beforeEach(function () {
    Spectator::using('openapi.yaml');
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

it('saves converted disposition atomically, updates lead and conversion metrics, and unlocks next call', function () {
    Queue::fake();
    Event::fake([CallUpdated::class]);

    $now = CarbonImmutable::create(2026, 12, 9, 10, 0, 0, 'UTC');
    CarbonImmutable::setTestNow($now);

    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create(['branch_id' => $branch->id]);
    $customer = Customer::factory()->create(['branch_id' => $branch->id]);
    $lead = Lead::factory()->create([
        'branch_id' => $branch->id,
        'customer_id' => $customer->id,
        'assigned_to' => $emp->id,
        'status' => LeadStatus::Contacted,
    ]);

    $call = Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $emp->id,
        'lead_id' => $lead->id,
        'customer_id' => $customer->id,
        'direction' => CallDirection::Outbound,
        'status' => CallStatus::Ended,
        'answered_at' => $now->subMinutes(2),
        'ended_at' => $now->subMinute(),
        'disposition_required' => true,
        'disposition_saved_at' => null,
    ]);

    Sanctum::actingAs($emp);

    // Confirm /me and POST /calls are blocked beforehand
    $this->getJson('/api/v1/me')->assertJsonPath('pending_call_id', (string) $call->id);
    $this->postJson('/api/v1/calls', [
        'phone' => '+919876543210',
        'client_request_id' => (string) Str::uuid(),
    ])->assertValidResponse(409)->assertJsonPath('error.code', 'DISPOSITION_REQUIRED');

    $res = $this->putJson("/api/v1/calls/{$call->id}/disposition", [
        'disposition' => 'converted',
        'notes' => 'Signed annual contract',
    ]);
    $res->assertValidRequest()->assertStatus(200);
    expect($res->json('disposition'))->toBe('converted')
        ->and($res->json('notes'))->toBe('Signed annual contract')
        ->and($res->json('disposition_required'))->toBeFalse();

    $call->refresh();
    $lead->refresh();
    expect($call->disposition)->toBe(Disposition::Converted)
        ->and($call->disposition_saved_at)->not->toBeNull()
        ->and($lead->status)->toBe(LeadStatus::Converted)
        ->and($lead->last_contacted_at)->not->toBeNull()
        ->and(Interaction::where('call_id', $call->id)->where('type', InteractionType::Call)->count())->toBe(1)
        ->and(app(ActivityMetrics::class)->forEmployee($emp, ActivityMetrics::RANGE_TODAY)['counts']['conversions'])->toBe(1);

    Event::assertDispatchedTimes(CallUpdated::class, 1);

    // /me pending_call_id cleared and next outbound call unlocked
    $this->getJson('/api/v1/me')->assertJsonPath('pending_call_id', null);
    $this->postJson('/api/v1/calls', [
        'phone' => '+919876543210',
        'client_request_id' => (string) Str::uuid(),
    ])->assertStatus(201);
});

it('creates callback follow-up and updates lead for callback_requested, and updates lead for interested, not_interested, and wrong_number', function () {
    $now = CarbonImmutable::create(2026, 12, 9, 10, 0, 0, 'UTC');
    CarbonImmutable::setTestNow($now);

    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create(['branch_id' => $branch->id]);

    Sanctum::actingAs($emp);

    $mapping = [
        ['disposition' => 'interested', 'lead_status' => LeadStatus::Interested],
        ['disposition' => 'not_interested', 'lead_status' => LeadStatus::NotInterested],
        ['disposition' => 'wrong_number', 'lead_status' => LeadStatus::WrongNumber],
    ];

    foreach ($mapping as $case) {
        $lead = Lead::factory()->create(['branch_id' => $branch->id, 'assigned_to' => $emp->id, 'status' => LeadStatus::New]);
        $call = Call::factory()->create([
            'branch_id' => $branch->id,
            'employee_id' => $emp->id,
            'lead_id' => $lead->id,
            'customer_id' => $lead->customer_id,
            'status' => CallStatus::Ended,
            'disposition_required' => true,
        ]);

        $this->putJson("/api/v1/calls/{$call->id}/disposition", [
            'disposition' => $case['disposition'],
        ])->assertValidRequest()->assertStatus(200);

        expect($lead->fresh()->status)->toBe($case['lead_status']);
    }

    // Callback requested creates follow-up and sets callback_pending
    $cbLead = Lead::factory()->create(['branch_id' => $branch->id, 'assigned_to' => $emp->id, 'status' => LeadStatus::Contacted]);
    $cbCall = Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $emp->id,
        'lead_id' => $cbLead->id,
        'customer_id' => $cbLead->customer_id,
        'counterparty_phone' => '+919876543210',
        'status' => CallStatus::Ended,
        'disposition_required' => true,
    ]);

    $callbackAt = $now->addDays(1)->toIso8601ZuluString();
    $this->putJson("/api/v1/calls/{$cbCall->id}/disposition", [
        'disposition' => 'callback_requested',
        'notes' => 'Call after 10 AM',
        'callback_at' => $callbackAt,
    ])->assertValidRequest()->assertStatus(200);

    $followUp = FollowUp::where('source_call_id', $cbCall->id)->first();
    expect($followUp)->not->toBeNull()
        ->and($followUp->reason)->toBe(FollowUpReason::CallbackRequested)
        ->and($followUp->status)->toBe(FollowUpStatus::Scheduled)
        ->and($followUp->due_at->toIso8601ZuluString())->toBe($callbackAt)
        ->and($cbLead->fresh()->status)->toBe(LeadStatus::CallbackPending);
});

it('validates callback_at rules, prevents duplicate saves, and enforces ownership and eligibility', function () {
    $now = CarbonImmutable::create(2026, 12, 9, 10, 0, 0, 'UTC');
    CarbonImmutable::setTestNow($now);

    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();
    $empA1 = User::factory()->employee()->create(['branch_id' => $branchA->id]);
    $empA2 = User::factory()->employee()->create(['branch_id' => $branchA->id]);
    $empB = User::factory()->employee()->create(['branch_id' => $branchB->id]);

    $call = Call::factory()->create([
        'branch_id' => $branchA->id,
        'employee_id' => $empA1->id,
        'status' => CallStatus::Ended,
        'disposition_required' => true,
    ]);
    $noDispCall = Call::factory()->create([
        'branch_id' => $branchA->id,
        'employee_id' => $empA1->id,
        'status' => CallStatus::Unanswered,
        'disposition_required' => false,
    ]);
    $branchBCall = Call::factory()->create([
        'branch_id' => $branchB->id,
        'employee_id' => $empB->id,
        'status' => CallStatus::Ended,
        'disposition_required' => true,
    ]);

    // Unauthorized same-branch employee & cross-branch employee
    Sanctum::actingAs($empA2);
    $this->putJson("/api/v1/calls/{$call->id}/disposition", ['disposition' => 'interested'])
        ->assertValidResponse(403)
        ->assertJsonPath('error.code', 'FORBIDDEN');

    $this->putJson("/api/v1/calls/{$branchBCall->id}/disposition", ['disposition' => 'interested'])
        ->assertStatus(404)
        ->assertJsonPath('error.code', 'NOT_FOUND');

    Sanctum::actingAs($empA1);

    // Missing callback_at when callback_requested
    $this->putJson("/api/v1/calls/{$call->id}/disposition", [
        'disposition' => 'callback_requested',
    ])->assertValidResponse(422)->assertJsonStructure(['error' => ['details' => ['fields' => ['callback_at']]]]);

    // Past callback_at rejected
    $this->putJson("/api/v1/calls/{$call->id}/disposition", [
        'disposition' => 'callback_requested',
        'callback_at' => $now->subMinute()->toIso8601ZuluString(),
    ])->assertValidResponse(422)->assertJsonStructure(['error' => ['details' => ['fields' => ['callback_at']]]]);

    // Unexpected callback_at on non-callback disposition rejected
    $this->putJson("/api/v1/calls/{$call->id}/disposition", [
        'disposition' => 'interested',
        'callback_at' => $now->addHour()->toIso8601ZuluString(),
    ])->assertValidResponse(422)->assertJsonStructure(['error' => ['details' => ['fields' => ['callback_at']]]]);

    // Call without disposition_required rejected
    $this->putJson("/api/v1/calls/{$noDispCall->id}/disposition", [
        'disposition' => 'interested',
    ])->assertValidResponse(422);

    // Valid save then second save rejected -> no duplicates
    $this->putJson("/api/v1/calls/{$call->id}/disposition", ['disposition' => 'interested'])->assertStatus(200);
    $this->putJson("/api/v1/calls/{$call->id}/disposition", ['disposition' => 'converted'])->assertValidResponse(422);

    expect(Interaction::where('call_id', $call->id)->count())->toBe(1)
        ->and($call->fresh()->disposition)->toBe(Disposition::Interested);
});

it('handles customerless direct-phone call dispositions and rolls back atomically on write failure', function () {
    $now = CarbonImmutable::create(2026, 12, 9, 10, 0, 0, 'UTC');
    CarbonImmutable::setTestNow($now);

    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create(['branch_id' => $branch->id]);

    $directCall = Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $emp->id,
        'lead_id' => null,
        'customer_id' => null,
        'counterparty_phone' => '+919800001234',
        'status' => CallStatus::Ended,
        'disposition_required' => true,
    ]);

    Sanctum::actingAs($emp);

    $this->putJson("/api/v1/calls/{$directCall->id}/disposition", [
        'disposition' => 'callback_requested',
        'notes' => 'Follow up on manual dial',
        'callback_at' => $now->addHours(3)->toIso8601ZuluString(),
    ])->assertValidRequest()->assertStatus(200);

    expect(Customer::count())->toBe(0)
        ->and(Interaction::where('call_id', $directCall->id)->whereNull('customer_id')->count())->toBe(1)
        ->and(FollowUp::where('source_call_id', $directCall->id)->whereNull('customer_id')->count())->toBe(1);

    // Simulated failure during FollowUp creation rolls back Call disposition & Interaction!
    $failingCall = Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $emp->id,
        'status' => CallStatus::Ended,
        'disposition_required' => true,
    ]);

    FollowUp::creating(function () {
        throw new RuntimeException('Simulated DB follow-up write failure');
    });

    try {
        $this->putJson("/api/v1/calls/{$failingCall->id}/disposition", [
            'disposition' => 'callback_requested',
            'callback_at' => $now->addHours(4)->toIso8601ZuluString(),
        ])->assertStatus(500)->assertJsonPath('error.code', 'SERVER_ERROR');
    } finally {
        FollowUp::flushEventListeners();
    }

    $failingCall->refresh();
    expect($failingCall->disposition)->toBeNull()
        ->and($failingCall->disposition_saved_at)->toBeNull()
        ->and(Interaction::where('call_id', $failingCall->id)->count())->toBe(0);
});
