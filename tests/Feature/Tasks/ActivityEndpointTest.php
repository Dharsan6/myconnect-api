<?php

use App\Enums\CallDirection;
use App\Enums\CallStatus;
use App\Enums\Disposition;
use App\Enums\FollowUpStatus;
use App\Models\Branch;
use App\Models\Call;
use App\Models\Customer;
use App\Models\FollowUp;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spectator\Spectator;

uses(RefreshDatabase::class);

beforeEach(function () {
    Spectator::using('openapi.yaml');
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

it('returns employee activity counts and recent calls for today, week, and month and prevents metric inflation', function () {
    $nowUtc = CarbonImmutable::create(2026, 12, 9, 10, 0, 0, 'UTC');
    CarbonImmutable::setTestNow($nowUtc);

    $branch = Branch::factory()->create(['timezone' => 'Asia/Kolkata']);
    $otherBranch = Branch::factory()->create(['timezone' => 'Asia/Kolkata']);
    $emp = User::factory()->employee()->create(['branch_id' => $branch->id]);
    $otherEmp = User::factory()->employee()->create(['branch_id' => $otherBranch->id]);
    $customer = Customer::factory()->create(['branch_id' => $branch->id, 'name' => 'Vikram Rao', 'phone' => '+919876543210']);

    $convertedCall = Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $emp->id,
        'customer_id' => $customer->id,
        'counterparty_phone' => $customer->phone,
        'direction' => CallDirection::Outbound,
        'status' => CallStatus::Ended,
        'started_at' => $nowUtc->subMinutes(30),
        'answered_at' => $nowUtc->subMinutes(29),
        'ended_at' => $nowUtc->subMinutes(25),
        'duration_seconds' => 240,
        'disposition' => Disposition::Converted,
        'disposition_saved_at' => $nowUtc->subMinutes(24),
    ]);

    // Employee-leg-only answered call
    Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $emp->id,
        'direction' => CallDirection::Outbound,
        'status' => CallStatus::Unanswered,
        'employee_leg_uuid' => 'emp-leg-only',
        'started_at' => $nowUtc->subMinutes(10),
        'answered_at' => null,
    ]);

    // Follow-up completed via endpoint twice -> still counts as 1
    $followUp = FollowUp::factory()->create([
        'branch_id' => $branch->id,
        'assigned_to' => $emp->id,
        'customer_id' => $customer->id,
        'status' => FollowUpStatus::Scheduled,
        'due_at' => $nowUtc->subHour(),
    ]);

    // Excluded other branch call
    Call::factory()->create([
        'branch_id' => $otherBranch->id,
        'employee_id' => $otherEmp->id,
        'direction' => CallDirection::Outbound,
        'status' => CallStatus::Ended,
        'started_at' => $nowUtc->subMinutes(5),
        'answered_at' => $nowUtc->subMinutes(4),
        'disposition' => Disposition::Converted,
        'disposition_saved_at' => $nowUtc->subMinutes(3),
    ]);

    Sanctum::actingAs($emp);

    $this->patchJson("/api/v1/follow-ups/{$followUp->id}", ['action' => 'complete'])->assertValidResponse(200);
    $this->patchJson("/api/v1/follow-ups/{$followUp->id}", ['action' => 'complete'])->assertValidResponse(200);

    $res = $this->getJson('/api/v1/me/activity?range=today')->assertStatus(200);
    $res->assertJsonStructure([
        'range',
        'counts' => ['outbound_calls', 'answered_calls', 'completed_follow_ups', 'conversions'],
        'recent_calls' => [[
            'id', 'direction', 'status', 'lead_id', 'customer_id',
            'customer_name', 'counterparty_phone_masked', 'started_at',
            'answered_at', 'ended_at', 'duration_seconds',
            'disposition_required', 'disposition', 'notes',
        ]],
    ]);

    expect($res->json('range'))->toBe('today')
        ->and($res->json('counts'))->toBe([
            'outbound_calls' => 2,
            'answered_calls' => 1,
            'completed_follow_ups' => 1,
            'conversions' => 1,
        ])
        ->and($res->json('recent_calls'))->toHaveCount(2)
        ->and($res->json('recent_calls.1.id'))->toBe((string) $convertedCall->id)
        ->and($res->json('recent_calls.1.counterparty_phone_masked'))->toBe('+91 98••• ••210');

    // Default range is week; invalid range is rejected with 422
    $this->getJson('/api/v1/me/activity')
        ->assertStatus(200)
        ->assertJsonPath('range', 'week');

    $this->getJson('/api/v1/me/activity?range=month')
        ->assertStatus(200)
        ->assertJsonPath('range', 'month');

    $this->getJson('/api/v1/me/activity?range=quarter')
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'VALIDATION_FAILED');
});

it('validates empty activity response directly against Spectator OpenAPI schema', function () {
    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create(['branch_id' => $branch->id]);

    Sanctum::actingAs($emp);

    $this->getJson('/api/v1/me/activity?range=today')
        ->assertValidRequest()
        ->assertValidResponse(200)
        ->assertExactJson([
            'range' => 'today',
            'counts' => [
                'outbound_calls' => 0,
                'answered_calls' => 0,
                'completed_follow_ups' => 0,
                'conversions' => 0,
            ],
            'recent_calls' => [],
        ]);
});
