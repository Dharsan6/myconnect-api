<?php

use App\Enums\CallStatus;
use App\Enums\Disposition;
use App\Enums\InteractionType;
use App\Enums\LeadStatus;
use App\Models\Branch;
use App\Models\Call;
use App\Models\Customer;
use App\Models\Interaction;
use App\Models\Lead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Spectator\Spectator;

uses(RefreshDatabase::class);

beforeEach(function () {
    Spectator::using('openapi.yaml');
});

it('supports searching leads by customer name or phone and filtering by status', function () {
    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create(['branch_id' => $branch->id]);

    $cust1 = Customer::factory()->create([
        'branch_id' => $branch->id,
        'name' => 'Aarav Sharma',
        'phone' => '+919876543210',
    ]);
    $cust2 = Customer::factory()->create([
        'branch_id' => $branch->id,
        'name' => 'Priya Nair',
        'phone' => '+919811122233',
    ]);

    $lead1 = Lead::factory()->create([
        'branch_id' => $branch->id,
        'customer_id' => $cust1->id,
        'assigned_to' => $emp->id,
        'status' => LeadStatus::Interested,
    ]);
    $lead2 = Lead::factory()->create([
        'branch_id' => $branch->id,
        'customer_id' => $cust2->id,
        'assigned_to' => $emp->id,
        'status' => LeadStatus::New,
    ]);

    Sanctum::actingAs($emp);

    // Search by name
    $byName = $this->getJson('/api/v1/leads?q=Aarav')->assertValidResponse(200);
    expect(collect($byName->json('data'))->pluck('id')->all())->toBe([(string) $lead1->id]);

    // Search by phone
    $byPhone = $this->getJson('/api/v1/leads?q=22233')->assertValidResponse(200);
    expect(collect($byPhone->json('data'))->pluck('id')->all())->toBe([(string) $lead2->id]);

    // Filter by status
    $byStatus = $this->getJson('/api/v1/leads?status=interested')->assertValidResponse(200);
    expect(collect($byStatus->json('data'))->pluck('id')->all())->toBe([(string) $lead1->id]);

    // Invalid filter values
    $this->getJson('/api/v1/leads?status=invalid_status')
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'VALIDATION_FAILED')
        ->assertJsonStructure(['error' => ['code', 'message', 'details' => ['fields' => ['status']]]]);

    $this->getJson('/api/v1/leads?limit=100')
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'VALIDATION_FAILED')
        ->assertJsonStructure(['error' => ['code', 'message', 'details' => ['fields' => ['limit']]]]);
});

it('cursor-paginates leads deterministically by next_action_at asc then id with nullable next_action_at', function () {
    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create(['branch_id' => $branch->id]);

    $t1 = now()->addHours(1)->startOfSecond();
    $t2 = now()->addHours(2)->startOfSecond();

    $lNull1 = Lead::factory()->create(['branch_id' => $branch->id, 'assigned_to' => $emp->id, 'next_action_at' => null]);
    $lT2 = Lead::factory()->create(['branch_id' => $branch->id, 'assigned_to' => $emp->id, 'next_action_at' => $t2]);
    $lT1a = Lead::factory()->create(['branch_id' => $branch->id, 'assigned_to' => $emp->id, 'next_action_at' => $t1]);
    $lT1b = Lead::factory()->create(['branch_id' => $branch->id, 'assigned_to' => $emp->id, 'next_action_at' => $t1]);
    $lNull2 = Lead::factory()->create(['branch_id' => $branch->id, 'assigned_to' => $emp->id, 'next_action_at' => null]);

    $expectedIds = [
        (string) $lT1a->id,
        (string) $lT1b->id,
        (string) $lT2->id,
        (string) $lNull1->id,
        (string) $lNull2->id,
    ];

    Sanctum::actingAs($emp);

    $collected = [];
    $cursor = null;
    $pages = 0;

    do {
        $url = '/api/v1/leads?limit=2'.($cursor ? '&cursor='.urlencode($cursor) : '');
        $res = $this->getJson($url)->assertValidResponse(200);
        foreach ($res->json('data') as $item) {
            $collected[] = $item['id'];
        }
        $cursor = $res->json('next_cursor');
        $pages++;
    } while ($cursor !== null && $pages < 10);

    expect($pages)->toBe(3)
        ->and($collected)->toBe($expectedIds);
});

it('returns exact LeadDetail, Customer, and newest-first paginated Interaction schemas', function () {
    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create(['branch_id' => $branch->id, 'name' => 'Aarav Kulkarni']);
    $customer = Customer::factory()->create([
        'branch_id' => $branch->id,
        'name' => 'Riya Patel',
        'phone' => '+919876543210',
        'email' => 'riya@example.in',
        'city' => 'Pune',
        'tags' => ['priority'],
    ]);
    $lead = Lead::factory()->create([
        'branch_id' => $branch->id,
        'customer_id' => $customer->id,
        'assigned_to' => $emp->id,
        'status' => LeadStatus::Interested,
        'source' => 'website',
        'notes' => 'Interested in enterprise plan',
    ]);

    $call = Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $emp->id,
        'customer_id' => $customer->id,
        'status' => CallStatus::Ended,
        'disposition' => Disposition::Interested,
    ]);

    $oldest = Interaction::factory()->create([
        'branch_id' => $branch->id,
        'customer_id' => $customer->id,
        'employee_id' => $emp->id,
        'type' => InteractionType::Note,
        'summary' => 'Initial note',
        'occurred_at' => now()->subHours(3)->startOfSecond(),
    ]);
    $middle = Interaction::factory()->create([
        'branch_id' => $branch->id,
        'customer_id' => $customer->id,
        'employee_id' => $emp->id,
        'type' => InteractionType::Call,
        'call_id' => $call->id,
        'summary' => 'Connected call',
        'occurred_at' => now()->subHours(2)->startOfSecond(),
    ]);
    $newest = Interaction::factory()->create([
        'branch_id' => $branch->id,
        'customer_id' => $customer->id,
        'employee_id' => $emp->id,
        'type' => InteractionType::FollowUp,
        'summary' => 'Scheduled callback',
        'occurred_at' => now()->subHour()->startOfSecond(),
    ]);

    Sanctum::actingAs($emp);

    $this->getJson("/api/v1/leads/{$lead->id}")
        ->assertValidResponse(200)
        ->assertJsonPath('id', (string) $lead->id)
        ->assertJsonPath('phone_masked', '+91 98••• ••210')
        ->assertJsonPath('customer.id', (string) $customer->id)
        ->assertJsonPath('customer.name', 'Riya Patel');

    $this->getJson("/api/v1/customers/{$customer->id}")
        ->assertValidResponse(200)
        ->assertJsonPath('id', (string) $customer->id)
        ->assertJsonPath('tags', ['priority']);

    // Interactions newest first across 2 pages
    $page1 = $this->getJson("/api/v1/customers/{$customer->id}/interactions?limit=2")->assertValidResponse(200);
    expect(collect($page1->json('data'))->pluck('id')->all())->toBe([
        (string) $newest->id,
        (string) $middle->id,
    ]);
    expect($page1->json('data.1.call_status'))->toBe('ended')
        ->and($page1->json('data.1.disposition'))->toBe('interested')
        ->and($page1->json('data.1.employee_name'))->toBe('Aarav Kulkarni');

    $page2 = $this->getJson("/api/v1/customers/{$customer->id}/interactions?limit=2&cursor=".urlencode($page1->json('next_cursor')))
        ->assertValidResponse(200);
    expect(collect($page2->json('data'))->pluck('id')->all())->toBe([(string) $oldest->id])
        ->and($page2->json('next_cursor'))->toBeNull();
});

it('executes constant query counts on lead lists and interaction history without N+1 queries', function () {
    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create(['branch_id' => $branch->id]);

    // Small dataset (2 records, including call interaction so eager-loading queries match)
    $custSmall = Customer::factory()->create(['branch_id' => $branch->id]);
    $call = Call::factory()->create(['branch_id' => $branch->id, 'employee_id' => $emp->id, 'customer_id' => $custSmall->id]);
    Lead::factory()->count(2)->create([
        'branch_id' => $branch->id,
        'customer_id' => $custSmall->id,
        'assigned_to' => $emp->id,
    ]);
    Interaction::factory()->create([
        'branch_id' => $branch->id,
        'customer_id' => $custSmall->id,
        'employee_id' => $emp->id,
        'type' => InteractionType::Note,
    ]);
    Interaction::factory()->create([
        'branch_id' => $branch->id,
        'customer_id' => $custSmall->id,
        'employee_id' => $emp->id,
        'call_id' => $call->id,
        'type' => InteractionType::Call,
    ]);

    Sanctum::actingAs($emp);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $this->getJson('/api/v1/leads?limit=50')->assertValidResponse(200);
    $leadsSmallCount = count(DB::getQueryLog());

    DB::flushQueryLog();
    $this->getJson("/api/v1/customers/{$custSmall->id}/interactions?limit=50")->assertValidResponse(200);
    $interactionsSmallCount = count(DB::getQueryLog());
    DB::disableQueryLog();

    // Large dataset (15 additional records)
    Lead::factory()->count(15)->create([
        'branch_id' => $branch->id,
        'customer_id' => $custSmall->id,
        'assigned_to' => $emp->id,
    ]);
    Interaction::factory()->count(15)->create([
        'branch_id' => $branch->id,
        'customer_id' => $custSmall->id,
        'employee_id' => $emp->id,
        'call_id' => $call->id,
        'type' => InteractionType::Call,
    ]);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $this->getJson('/api/v1/leads?limit=50')->assertValidResponse(200);
    $leadsLargeCount = count(DB::getQueryLog());

    DB::flushQueryLog();
    $this->getJson("/api/v1/customers/{$custSmall->id}/interactions?limit=50")->assertValidResponse(200);
    $interactionsLargeCount = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($leadsLargeCount)->toBeLessThanOrEqual(4)
        ->and($leadsLargeCount)->toBe($leadsSmallCount)
        ->and($interactionsLargeCount)->toBeLessThanOrEqual(8)
        ->and($interactionsLargeCount)->toBe($interactionsSmallCount);
});
