<?php

use App\Enums\CallDirection;
use App\Enums\CallStatus;
use App\Models\Branch;
use App\Models\Call;
use App\Models\Customer;
use App\Models\FollowUp;
use App\Models\Interaction;
use App\Models\Lead;
use App\Models\User;
use App\Models\WebhookEvent;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

it('attaches X-Request-Id correlation headers and rejects malformed header injection', function () {
    $res1 = $this->getJson('/api/v1/health');
    $res1->assertStatus(200);
    $header1 = $res1->headers->get('X-Request-Id');
    expect($header1)->not->toBeNull()
        ->and(Str::isUuid($header1))->toBeTrue();

    // Valid client correlation ID is preserved
    $res2 = $this->withHeaders(['X-Request-Id' => 'mobile-req-123456'])
        ->getJson('/api/v1/health');
    $res2->assertStatus(200);
    expect($res2->headers->get('X-Request-Id'))->toBe('mobile-req-123456');

    // Malformed / CRLF-style header is rejected and replaced with clean UUID
    $res3 = $this->withHeaders(['X-Request-Id' => 'bad value!@#$%'])
        ->getJson('/api/v1/health');
    $res3->assertStatus(200);
    expect(Str::isUuid((string) $res3->headers->get('X-Request-Id')))->toBeTrue();
});

it('allows only configured browser origins for API and Reverb authorization CORS preflight', function () {
    config(['cors.allowed_origins' => ['https://app.example.test']]);

    $this->withHeaders([
        'Origin' => 'https://app.example.test',
        'Access-Control-Request-Method' => 'POST',
        'Access-Control-Request-Headers' => 'Authorization, Content-Type',
    ])->call('OPTIONS', '/api/v1/auth/login')
        ->assertOk()
        ->assertHeader('Access-Control-Allow-Origin', 'https://app.example.test');

    $this->withHeaders([
        'Origin' => 'https://untrusted.example.test',
        'Access-Control-Request-Method' => 'POST',
    ])->call('OPTIONS', '/broadcasting/auth')
        ->assertOk()
        // A single configured origin is emitted consistently; it must never
        // reflect the untrusted Origin value back to the browser.
        ->assertHeader('Access-Control-Allow-Origin', 'https://app.example.test');
});

it('rate limits POST /api/v1/calls after 10 attempts per minute per user with 429 RATE_LIMITED', function () {
    Queue::fake();

    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create([
        'branch_id' => $branch->id,
        'registered_phone' => '+919000000101',
    ]);
    $customer = Customer::factory()->create(['branch_id' => $branch->id, 'phone' => '+919876543210']);
    $lead = Lead::factory()->create([
        'branch_id' => $branch->id,
        'customer_id' => $customer->id,
        'assigned_to' => $emp->id,
    ]);

    Sanctum::actingAs($emp);

    $activeCall = Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $emp->id,
        'status' => CallStatus::Connecting,
    ]);

    // First 10 requests hit business logic (409 EMPLOYEE_BUSY), 11th hits rate limiter (429 RATE_LIMITED)
    for ($i = 1; $i <= 10; $i++) {
        $this->postJson('/api/v1/calls', [
            'lead_id' => (string) $lead->id,
            'client_request_id' => (string) Str::uuid(),
        ])->assertStatus(409);
    }

    $this->postJson('/api/v1/calls', [
        'lead_id' => (string) $lead->id,
        'client_request_id' => (string) Str::uuid(),
    ])->assertStatus(429)
        ->assertJsonPath('error.code', 'RATE_LIMITED');

    expect($activeCall->fresh()->status)->toBe(CallStatus::Connecting);
});

it('enforces Plivo signature failure across all 11 webhook routes and recovers orphaned webhook events on schedule', function () {
    Queue::fake();

    $webhookRoutes = [
        '/webhooks/plivo/outbound/answer',
        '/webhooks/plivo/outbound/ring',
        '/webhooks/plivo/outbound/hangup',
        '/webhooks/plivo/outbound/dial-callback',
        '/webhooks/plivo/outbound/dial-action',
        '/webhooks/plivo/inbound/answer',
        '/webhooks/plivo/inbound/extension',
        '/webhooks/plivo/inbound/dial-result',
        '/webhooks/plivo/inbound/dial-callback',
        '/webhooks/plivo/inbound/hangup',
        '/webhooks/plivo/recording',
    ];

    foreach ($webhookRoutes as $uri) {
        $this->postJson($uri, ['CallUUID' => 'unauth-check'])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'FORBIDDEN');
    }

    // Stale unprocessed webhook event is recovered; fresh in-flight or already-processed rows are untouched
    $stale = WebhookEvent::query()->create([
        'provider' => 'plivo',
        'unique_key' => 'plivo:orphaned:1',
        'payload' => ['handler' => 'hangup'],
        'processed_at' => null,
        'last_dispatched_at' => CarbonImmutable::now('UTC')->subMinutes(2),
    ]);

    WebhookEvent::query()->create([
        'provider' => 'plivo',
        'unique_key' => 'plivo:fresh:1',
        'payload' => ['handler' => 'hangup'],
        'processed_at' => null,
        'last_dispatched_at' => CarbonImmutable::now('UTC')->subSeconds(5),
    ]);

    WebhookEvent::query()->create([
        'provider' => 'plivo',
        'unique_key' => 'plivo:done:1',
        'payload' => ['handler' => 'hangup'],
        'processed_at' => CarbonImmutable::now('UTC')->subMinute(),
        'last_dispatched_at' => CarbonImmutable::now('UTC')->subMinutes(3),
    ]);

    $this->artisan('webhooks:recover-orphaned --stale-seconds=30')->assertExitCode(0);

    Queue::assertPushed(\App\Jobs\ProcessPlivoWebhookEvent::class, 1);
    expect($stale->fresh()->last_dispatched_at->greaterThan(CarbonImmutable::now('UTC')->subSeconds(10)))->toBeTrue();
});

it('executes bounded constant queries on busiest CRM/task endpoints without N+1 scaling', function () {
    $branch = Branch::factory()->create(['timezone' => 'Asia/Kolkata']);
    $emp = User::factory()->employee()->create(['branch_id' => $branch->id]);

    $customers = Customer::factory()->count(15)->create(['branch_id' => $branch->id]);
    foreach ($customers as $i => $customer) {
        $lead = Lead::factory()->create([
            'branch_id' => $branch->id,
            'customer_id' => $customer->id,
            'assigned_to' => $emp->id,
        ]);
        FollowUp::factory()->create([
            'branch_id' => $branch->id,
            'assigned_to' => $emp->id,
            'lead_id' => $lead->id,
            'customer_id' => $customer->id,
            'queue' => null,
            'due_at' => CarbonImmutable::now('UTC')->subMinutes(10 + $i),
        ]);
        Call::factory()->create([
            'branch_id' => $branch->id,
            'employee_id' => $emp->id,
            'lead_id' => $lead->id,
            'customer_id' => $customer->id,
            'direction' => CallDirection::Outbound,
            'status' => CallStatus::Ended,
        ]);
    }
    Interaction::factory()->count(15)->create([
        'branch_id' => $branch->id,
        'customer_id' => $customers->first()->id,
        'employee_id' => $emp->id,
    ]);

    Sanctum::actingAs($emp);

    $endpoints = [
        '/api/v1/leads',
        '/api/v1/follow-ups',
        '/api/v1/me/today',
        '/api/v1/calls',
        '/api/v1/customers/'.$customers->first()->id.'/interactions',
    ];

    foreach ($endpoints as $uri) {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson($uri)->assertStatus(200);
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        expect($count)->toBeLessThanOrEqual(15, "Query count regression on {$uri}: {$count} queries");
    }
});
