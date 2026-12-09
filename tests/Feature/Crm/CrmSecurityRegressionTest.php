<?php

use App\Enums\CallStatus;
use App\Models\Branch;
use App\Models\Call;
use App\Models\Customer;
use App\Models\Interaction;
use App\Models\Lead;
use App\Models\Recording;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spectator\Spectator;

uses(RefreshDatabase::class);

beforeEach(function () {
    Spectator::using('openapi.yaml');
});

it('rejects unauthenticated CRM requests and manipulated IDs', function () {
    $this->getJson('/api/v1/leads')->assertStatus(401)->assertJsonPath('error.code', 'UNAUTHENTICATED');
    $this->getJson('/api/v1/leads/1')->assertStatus(401)->assertJsonPath('error.code', 'UNAUTHENTICATED');
    $this->getJson('/api/v1/customers/1')->assertStatus(401)->assertJsonPath('error.code', 'UNAUTHENTICATED');
    $this->getJson('/api/v1/customers/1/interactions')->assertStatus(401)->assertJsonPath('error.code', 'UNAUTHENTICATED');

    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create(['branch_id' => $branch->id]);
    $cust = Customer::factory()->create(['branch_id' => $branch->id]);
    $lead = Lead::factory()->create(['branch_id' => $branch->id, 'customer_id' => $cust->id, 'assigned_to' => $emp->id]);

    Sanctum::actingAs($emp);

    $this->getJson("/api/v1/leads/{$lead->id}abc")->assertStatus(404)->assertJsonPath('error.code', 'NOT_FOUND');
    $this->getJson("/api/v1/customers/{$cust->id}abc")->assertStatus(404)->assertJsonPath('error.code', 'NOT_FOUND');
    $this->getJson('/api/v1/leads/999999')->assertValidResponse(404)->assertJsonPath('error.code', 'NOT_FOUND');
});

it('prevents search OR conditions and client-supplied branch_id parameters from bypassing isolation', function () {
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();

    $empA1 = User::factory()->employee()->create(['branch_id' => $branchA->id]);
    $empA2 = User::factory()->employee()->create(['branch_id' => $branchA->id]);
    $empB = User::factory()->employee()->create(['branch_id' => $branchB->id]);

    $custA1 = Customer::factory()->create(['branch_id' => $branchA->id, 'name' => 'Alpha Match', 'phone' => '+919876543210']);
    $leadA1 = Lead::factory()->create(['branch_id' => $branchA->id, 'customer_id' => $custA1->id, 'assigned_to' => $empA1->id]);

    $custA2 = Customer::factory()->create(['branch_id' => $branchA->id, 'name' => 'Alpha Colleague', 'phone' => '+919876543211']);
    Lead::factory()->create(['branch_id' => $branchA->id, 'customer_id' => $custA2->id, 'assigned_to' => $empA2->id]);

    $custB = Customer::factory()->create(['branch_id' => $branchB->id, 'name' => 'Alpha Branch B', 'phone' => '+919876543212']);
    Lead::factory()->create(['branch_id' => $branchB->id, 'customer_id' => $custB->id, 'assigned_to' => $empB->id]);

    Sanctum::actingAs($empA1);

    // Wildcard % is escaped so it cannot match unauthorized records; OR search + forged branch_id returns ONLY empA1's lead
    $wildcard = $this->getJson("/api/v1/leads?q=%&branch_id={$branchB->id}")->assertValidResponse(200);
    expect($wildcard->json('data'))->toBe([]);

    $resAlpha = $this->getJson("/api/v1/leads?q=Alpha&branch_id={$branchB->id}")->assertValidResponse(200);
    expect(collect($resAlpha->json('data'))->pluck('id')->all())->toBe([(string) $leadA1->id]);
});

it('masks list phone numbers and returns full phone only when permitted by policy', function () {
    $branch = Branch::factory()->create();
    $team = Team::factory()->create(['branch_id' => $branch->id]);

    $superAdmin = User::factory()->superAdmin()->create();
    $admin = User::factory()->branchAdmin()->create(['branch_id' => $branch->id]);
    $leader = User::factory()->teamLeader()->create(['branch_id' => $branch->id, 'team_id' => $team->id]);
    $emp = User::factory()->employee()->create(['branch_id' => $branch->id, 'team_id' => $team->id]);

    $customer = Customer::factory()->create([
        'branch_id' => $branch->id,
        'phone' => '+919876543210',
    ]);
    $lead = Lead::factory()->create([
        'branch_id' => $branch->id,
        'customer_id' => $customer->id,
        'assigned_to' => $emp->id,
    ]);
    $call = Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $emp->id,
        'customer_id' => $customer->id,
        'employee_leg_uuid' => 'secret-emp-leg-uuid',
        'customer_leg_uuid' => 'secret-cust-leg-uuid',
        'status' => CallStatus::Ended,
    ]);
    Recording::factory()->create([
        'branch_id' => $branch->id,
        'call_id' => $call->id,
        'storage_key' => 'recordings/private-audio.mp3',
    ]);
    Interaction::factory()->create([
        'branch_id' => $branch->id,
        'customer_id' => $customer->id,
        'call_id' => $call->id,
        'employee_id' => $emp->id,
    ]);

    // Employee sees masked phone on list and NO unmasked phone on LeadDetail / Customer, plus NO recording or provider UUIDs
    Sanctum::actingAs($emp);
    $list = $this->getJson('/api/v1/leads')->assertValidResponse(200);
    expect($list->json('data.0.phone_masked'))->toBe('+91 98••• ••210')
        ->and($list->json('data.0'))->not->toHaveKey('phone');

    $leadDetail = $this->getJson("/api/v1/leads/{$lead->id}")->assertValidResponse(200);
    expect($leadDetail->json('phone_masked'))->toBe('+91 98••• ••210')
        ->and($leadDetail->json('customer'))->not->toHaveKey('phone');

    $custDetail = $this->getJson("/api/v1/customers/{$customer->id}")->assertValidResponse(200);
    expect($custDetail->json())->not->toHaveKey('phone');

    $interactions = $this->getJson("/api/v1/customers/{$customer->id}/interactions")->assertValidResponse(200);
    $rawResponses = $leadDetail->getContent().$custDetail->getContent().$interactions->getContent();
    expect($rawResponses)->not->toContain('secret-emp-leg-uuid')
        ->and($rawResponses)->not->toContain('secret-cust-leg-uuid')
        ->and($rawResponses)->not->toContain('private-audio.mp3');

    // Team Leader, Branch Admin, and Super Admin ARE permitted to view full phone on Customer / LeadDetail
    foreach ([$leader, $admin, $superAdmin] as $privilegedUser) {
        Sanctum::actingAs($privilegedUser);

        $this->getJson("/api/v1/customers/{$customer->id}")
            ->assertValidResponse(200)
            ->assertJsonPath('phone', '+919876543210');

        $this->getJson("/api/v1/leads/{$lead->id}")
            ->assertValidResponse(200)
            ->assertJsonPath('customer.phone', '+919876543210');
    }
});

it('preserves B2 profile pending_call_id behavior with BelongsToBranch active on Call', function () {
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();

    $empA = User::factory()->employee()->create(['branch_id' => $branchA->id]);
    $empB = User::factory()->employee()->create(['branch_id' => $branchB->id]);

    $pendingCallA = Call::factory()->create([
        'branch_id' => $branchA->id,
        'employee_id' => $empA->id,
        'status' => CallStatus::Ended,
        'disposition_required' => true,
        'disposition_saved_at' => null,
    ]);

    Call::factory()->create([
        'branch_id' => $branchB->id,
        'employee_id' => $empB->id,
        'status' => CallStatus::Ended,
        'disposition_required' => true,
        'disposition_saved_at' => null,
    ]);

    Sanctum::actingAs($empA);

    $this->getJson('/api/v1/me')
        ->assertValidResponse(200)
        ->assertJsonPath('pending_call_id', (string) $pendingCallA->id);
});
