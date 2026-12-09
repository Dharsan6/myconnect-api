<?php

use App\Enums\InteractionType;
use App\Models\Branch;
use App\Models\Call;
use App\Models\Customer;
use App\Models\FollowUp;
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

it('isolates same-branch leads, customers, and interactions between employees', function () {
    $branch = Branch::factory()->create();
    $team = Team::factory()->create(['branch_id' => $branch->id]);

    $emp1 = User::factory()->employee()->create(['branch_id' => $branch->id, 'team_id' => $team->id]);
    $emp2 = User::factory()->employee()->create(['branch_id' => $branch->id, 'team_id' => $team->id]);

    $cust1 = Customer::factory()->create(['branch_id' => $branch->id]);
    $lead1 = Lead::factory()->create(['branch_id' => $branch->id, 'customer_id' => $cust1->id, 'assigned_to' => $emp1->id]);
    Interaction::factory()->create([
        'branch_id' => $branch->id,
        'customer_id' => $cust1->id,
        'employee_id' => $emp1->id,
        'type' => InteractionType::Note,
    ]);

    $cust2 = Customer::factory()->create(['branch_id' => $branch->id]);
    $lead2 = Lead::factory()->create(['branch_id' => $branch->id, 'customer_id' => $cust2->id, 'assigned_to' => $emp2->id]);
    Interaction::factory()->create([
        'branch_id' => $branch->id,
        'customer_id' => $cust2->id,
        'employee_id' => $emp2->id,
        'type' => InteractionType::Note,
    ]);

    Sanctum::actingAs($emp1);

    // Allowed own lead, customer, interactions
    $this->getJson("/api/v1/leads/{$lead1->id}")->assertValidResponse(200);
    $this->getJson("/api/v1/customers/{$cust1->id}")->assertValidResponse(200);
    $this->getJson("/api/v1/customers/{$cust1->id}/interactions")->assertValidResponse(200);

    // Forbidden same-branch colleague records
    $this->getJson("/api/v1/leads/{$lead2->id}")
        ->assertValidResponse(403)
        ->assertJsonPath('error.code', 'FORBIDDEN');

    $this->getJson("/api/v1/customers/{$cust2->id}")
        ->assertValidResponse(403)
        ->assertJsonPath('error.code', 'FORBIDDEN');

    $this->getJson("/api/v1/customers/{$cust2->id}/interactions")
        ->assertValidResponse(403)
        ->assertJsonPath('error.code', 'FORBIDDEN');

    $list = $this->getJson('/api/v1/leads')->assertValidResponse(200);
    expect(collect($list->json('data'))->pluck('id')->all())->toBe([(string) $lead1->id]);
});

it('allows team leaders to access their own team records and blocks unauthorized teams', function () {
    $branch = Branch::factory()->create();
    $teamAlpha = Team::factory()->create(['branch_id' => $branch->id, 'name' => 'Alpha']);
    $teamBravo = Team::factory()->create(['branch_id' => $branch->id, 'name' => 'Bravo']);

    $leaderAlpha = User::factory()->teamLeader()->create(['branch_id' => $branch->id, 'team_id' => $teamAlpha->id]);
    $empAlpha = User::factory()->employee()->create(['branch_id' => $branch->id, 'team_id' => $teamAlpha->id]);
    $empBravo = User::factory()->employee()->create(['branch_id' => $branch->id, 'team_id' => $teamBravo->id]);

    $custAlpha = Customer::factory()->create(['branch_id' => $branch->id]);
    $leadAlpha = Lead::factory()->create(['branch_id' => $branch->id, 'customer_id' => $custAlpha->id, 'assigned_to' => $empAlpha->id]);
    Interaction::factory()->create(['branch_id' => $branch->id, 'customer_id' => $custAlpha->id, 'employee_id' => $empAlpha->id]);

    $custBravo = Customer::factory()->create(['branch_id' => $branch->id]);
    $leadBravo = Lead::factory()->create(['branch_id' => $branch->id, 'customer_id' => $custBravo->id, 'assigned_to' => $empBravo->id]);
    Interaction::factory()->create(['branch_id' => $branch->id, 'customer_id' => $custBravo->id, 'employee_id' => $empBravo->id]);

    Sanctum::actingAs($leaderAlpha);

    $list = $this->getJson('/api/v1/leads')->assertValidResponse(200);
    expect(collect($list->json('data'))->pluck('id')->all())->toBe([(string) $leadAlpha->id]);

    $this->getJson("/api/v1/leads/{$leadAlpha->id}")->assertValidResponse(200);
    $this->getJson("/api/v1/customers/{$custAlpha->id}")->assertValidResponse(200);
    $this->getJson("/api/v1/customers/{$custAlpha->id}/interactions")->assertValidResponse(200);

    $this->getJson("/api/v1/leads/{$leadBravo->id}")->assertValidResponse(403);
    $this->getJson("/api/v1/customers/{$custBravo->id}")->assertValidResponse(403);
    $this->getJson("/api/v1/customers/{$custBravo->id}/interactions")->assertValidResponse(403);
});

it('allows branch admins across their own branch and super admins across all branches', function () {
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();

    $adminA = User::factory()->branchAdmin()->create(['branch_id' => $branchA->id]);
    $superAdmin = User::factory()->superAdmin()->create();
    $empA = User::factory()->employee()->create(['branch_id' => $branchA->id]);
    $empB = User::factory()->employee()->create(['branch_id' => $branchB->id]);

    $custA = Customer::factory()->create(['branch_id' => $branchA->id]);
    $leadA = Lead::factory()->create(['branch_id' => $branchA->id, 'customer_id' => $custA->id, 'assigned_to' => $empA->id]);
    Interaction::factory()->create(['branch_id' => $branchA->id, 'customer_id' => $custA->id, 'employee_id' => $empA->id]);

    $custB = Customer::factory()->create(['branch_id' => $branchB->id]);
    $leadB = Lead::factory()->create(['branch_id' => $branchB->id, 'customer_id' => $custB->id, 'assigned_to' => $empB->id]);
    Interaction::factory()->create(['branch_id' => $branchB->id, 'customer_id' => $custB->id, 'employee_id' => $empB->id]);

    Sanctum::actingAs($adminA);
    $adminList = $this->getJson('/api/v1/leads')->assertValidResponse(200);
    expect(collect($adminList->json('data'))->pluck('id')->all())->toBe([(string) $leadA->id]);
    $this->getJson("/api/v1/leads/{$leadA->id}")->assertValidResponse(200);
    $this->getJson("/api/v1/customers/{$custA->id}")->assertValidResponse(200);
    $this->getJson("/api/v1/customers/{$custA->id}/interactions")->assertValidResponse(200);

    Sanctum::actingAs($superAdmin);
    $superList = $this->getJson('/api/v1/leads')->assertValidResponse(200);
    expect(collect($superList->json('data'))->pluck('id')->sort()->values()->all())
        ->toBe([(string) $leadA->id, (string) $leadB->id]);
    $this->getJson("/api/v1/leads/{$leadA->id}")->assertValidResponse(200);
    $this->getJson("/api/v1/leads/{$leadB->id}")->assertValidResponse(200);
    $this->getJson("/api/v1/customers/{$custB->id}")->assertValidResponse(200);
    $this->getJson("/api/v1/customers/{$custB->id}/interactions")->assertValidResponse(200);
});

it('enforces CallPolicy, FollowUpPolicy, InteractionPolicy, and RecordingPolicy for all roles', function () {
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();
    $team1 = Team::factory()->create(['branch_id' => $branchA->id]);
    $team2 = Team::factory()->create(['branch_id' => $branchA->id]);

    $superAdmin = User::factory()->superAdmin()->create();
    $adminA = User::factory()->branchAdmin()->create(['branch_id' => $branchA->id]);
    $leader1 = User::factory()->teamLeader()->create(['branch_id' => $branchA->id, 'team_id' => $team1->id]);
    $emp1 = User::factory()->employee()->create(['branch_id' => $branchA->id, 'team_id' => $team1->id]);
    $emp2 = User::factory()->employee()->create(['branch_id' => $branchA->id, 'team_id' => $team2->id]);
    $empB = User::factory()->employee()->create(['branch_id' => $branchB->id]);

    $cust1 = Customer::factory()->create(['branch_id' => $branchA->id]);
    $call1 = Call::factory()->create(['branch_id' => $branchA->id, 'employee_id' => $emp1->id, 'customer_id' => $cust1->id]);
    $call2 = Call::factory()->create(['branch_id' => $branchA->id, 'employee_id' => $emp2->id, 'customer_id' => $cust1->id]);
    $callB = Call::factory()->create(['branch_id' => $branchB->id, 'employee_id' => $empB->id]);

    $fu1 = FollowUp::factory()->create(['branch_id' => $branchA->id, 'assigned_to' => $emp1->id, 'customer_id' => $cust1->id]);
    $fu2 = FollowUp::factory()->create(['branch_id' => $branchA->id, 'assigned_to' => $emp2->id, 'customer_id' => $cust1->id]);

    $int1 = Interaction::factory()->create(['branch_id' => $branchA->id, 'customer_id' => $cust1->id, 'employee_id' => $emp1->id]);
    $int2 = Interaction::factory()->create(['branch_id' => $branchA->id, 'customer_id' => $cust1->id, 'employee_id' => $emp2->id]);

    $recA = Recording::factory()->create(['branch_id' => $branchA->id, 'call_id' => $call1->id]);
    $recB = Recording::factory()->create(['branch_id' => $branchB->id, 'call_id' => $callB->id]);

    // Employee 1
    expect($emp1->can('view', $call1))->toBeTrue()
        ->and($emp1->can('view', $call2))->toBeFalse()
        ->and($emp1->can('view', $fu1))->toBeTrue()
        ->and($emp1->can('view', $fu2))->toBeFalse()
        ->and($emp1->can('view', $recA))->toBeFalse();

    // Team Leader 1
    expect($leader1->can('view', $call1))->toBeTrue()
        ->and($leader1->can('view', $call2))->toBeFalse()
        ->and($leader1->can('view', $fu1))->toBeTrue()
        ->and($leader1->can('view', $fu2))->toBeFalse()
        ->and($leader1->can('view', $int1))->toBeTrue()
        ->and($leader1->can('view', $int2))->toBeFalse()
        ->and($leader1->can('view', $recA))->toBeFalse();

    // Branch Admin A
    expect($adminA->can('view', $call1))->toBeTrue()
        ->and($adminA->can('view', $call2))->toBeTrue()
        ->and($adminA->can('view', $callB))->toBeFalse()
        ->and($adminA->can('view', $recA))->toBeTrue()
        ->and($adminA->can('view', $recB))->toBeFalse();

    // Super Admin
    expect($superAdmin->can('view', $callB))->toBeTrue()
        ->and($superAdmin->can('view', $recB))->toBeTrue();
});
