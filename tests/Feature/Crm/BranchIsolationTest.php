<?php

use App\Models\Branch;
use App\Models\Call;
use App\Models\Customer;
use App\Models\FollowUp;
use App\Models\Interaction;
use App\Models\Lead;
use App\Models\Recording;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spectator\Spectator;

uses(RefreshDatabase::class);

beforeEach(function () {
    Spectator::using('openapi.yaml');
});

it('prevents a branch A employee from accessing branch B leads, customers, and interactions via direct URLs or lists', function () {
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();

    $empA = User::factory()->employee()->create(['branch_id' => $branchA->id]);
    $empB = User::factory()->employee()->create(['branch_id' => $branchB->id]);

    $custA = Customer::factory()->create(['branch_id' => $branchA->id, 'name' => 'Branch A Customer']);
    $leadA = Lead::factory()->create(['branch_id' => $branchA->id, 'customer_id' => $custA->id, 'assigned_to' => $empA->id]);

    $custB = Customer::factory()->create(['branch_id' => $branchB->id, 'name' => 'Branch B Secret Customer']);
    $leadB = Lead::factory()->create(['branch_id' => $branchB->id, 'customer_id' => $custB->id, 'assigned_to' => $empB->id]);
    Interaction::factory()->create(['branch_id' => $branchB->id, 'customer_id' => $custB->id, 'employee_id' => $empB->id]);

    Sanctum::actingAs($empA);

    // List only returns Branch A leads
    $list = $this->getJson('/api/v1/leads')->assertValidResponse(200);
    expect(collect($list->json('data'))->pluck('id')->all())->toBe([(string) $leadA->id]);

    // Direct URLs to Branch B records return contract-compliant 404
    $this->getJson("/api/v1/leads/{$leadB->id}")
        ->assertValidResponse(404)
        ->assertJsonPath('error.code', 'NOT_FOUND');

    $this->getJson("/api/v1/customers/{$custB->id}")
        ->assertValidResponse(404)
        ->assertJsonPath('error.code', 'NOT_FOUND');

    $this->getJson("/api/v1/customers/{$custB->id}/interactions")
        ->assertStatus(404)
        ->assertJsonPath('error.code', 'NOT_FOUND');
});

it('prevents a branch A admin from accessing branch B records', function () {
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();

    $adminA = User::factory()->branchAdmin()->create(['branch_id' => $branchA->id]);
    $empB = User::factory()->employee()->create(['branch_id' => $branchB->id]);

    $custB = Customer::factory()->create(['branch_id' => $branchB->id]);
    $leadB = Lead::factory()->create(['branch_id' => $branchB->id, 'customer_id' => $custB->id, 'assigned_to' => $empB->id]);
    Interaction::factory()->create(['branch_id' => $branchB->id, 'customer_id' => $custB->id, 'employee_id' => $empB->id]);

    Sanctum::actingAs($adminA);

    $list = $this->getJson('/api/v1/leads')->assertValidResponse(200);
    expect($list->json('data'))->toBe([]);

    $this->getJson("/api/v1/leads/{$leadB->id}")->assertValidResponse(404);
    $this->getJson("/api/v1/customers/{$custB->id}")->assertValidResponse(404);
    $this->getJson("/api/v1/customers/{$custB->id}/interactions")->assertStatus(404);
});

it('enforces BelongsToBranch global scope on all tenant-owned models and fails closed without branch context', function () {
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();

    $empA = User::factory()->employee()->create(['branch_id' => $branchA->id]);
    $empB = User::factory()->employee()->create(['branch_id' => $branchB->id]);

    $custA = Customer::factory()->create(['branch_id' => $branchA->id]);
    $custB = Customer::factory()->create(['branch_id' => $branchB->id]);

    $leadA = Lead::factory()->create(['branch_id' => $branchA->id, 'customer_id' => $custA->id, 'assigned_to' => $empA->id]);
    $leadB = Lead::factory()->create(['branch_id' => $branchB->id, 'customer_id' => $custB->id, 'assigned_to' => $empB->id]);

    $callA = Call::factory()->create(['branch_id' => $branchA->id, 'employee_id' => $empA->id, 'customer_id' => $custA->id]);
    $callB = Call::factory()->create(['branch_id' => $branchB->id, 'employee_id' => $empB->id, 'customer_id' => $custB->id]);

    $fuA = FollowUp::factory()->create(['branch_id' => $branchA->id, 'assigned_to' => $empA->id, 'customer_id' => $custA->id]);
    $fuB = FollowUp::factory()->create(['branch_id' => $branchB->id, 'assigned_to' => $empB->id, 'customer_id' => $custB->id]);

    Interaction::factory()->create(['branch_id' => $branchA->id, 'customer_id' => $custA->id, 'employee_id' => $empA->id]);
    Interaction::factory()->create(['branch_id' => $branchB->id, 'customer_id' => $custB->id, 'employee_id' => $empB->id]);

    Recording::factory()->create(['branch_id' => $branchA->id, 'call_id' => $callA->id]);
    Recording::factory()->create(['branch_id' => $branchB->id, 'call_id' => $callB->id]);

    Sanctum::actingAs($empA);

    expect(Lead::pluck('id')->all())->toBe([$leadA->id])
        ->and(Customer::pluck('id')->all())->toBe([$custA->id])
        ->and(Call::pluck('id')->all())->toBe([$callA->id])
        ->and(FollowUp::pluck('id')->all())->toBe([$fuA->id])
        ->and(Interaction::count())->toBe(1)
        ->and(Recording::count())->toBe(1);

    // Non-super_admin user without branch_id fails closed across all models
    $orphanUser = User::factory()->employee()->create(['branch_id' => null]);
    Sanctum::actingAs($orphanUser);

    expect(Lead::count())->toBe(0)
        ->and(Customer::count())->toBe(0)
        ->and(Call::count())->toBe(0)
        ->and(FollowUp::count())->toBe(0)
        ->and(Interaction::count())->toBe(0)
        ->and(Recording::count())->toBe(0);

    // Super admin sees across branches
    $superAdmin = User::factory()->superAdmin()->create();
    Sanctum::actingAs($superAdmin);

    expect(Lead::count())->toBe(2)
        ->and(Customer::count())->toBe(2)
        ->and(Call::count())->toBe(2)
        ->and(FollowUp::count())->toBe(2)
        ->and(Interaction::count())->toBe(2)
        ->and(Recording::count())->toBe(2);
});
