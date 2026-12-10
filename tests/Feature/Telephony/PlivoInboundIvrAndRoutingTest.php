<?php

use App\Enums\Availability;
use App\Enums\CallDirection;
use App\Enums\CallStatus;
use App\Enums\FollowUpQueue;
use App\Enums\FollowUpReason;
use App\Events\CallUpdated;
use App\Events\InboundCallReceived;
use App\Events\MissedCallCreated;
use App\Models\Branch;
use App\Models\Call;
use App\Models\Customer;
use App\Models\FollowUp;
use App\Models\Lead;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Services\Telephony\PlivoV3SignatureValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;

uses(RefreshDatabase::class);

function postSignedInboundWebhook(
    $testCase,
    string $pathWithQuery,
    array $params = [],
    string $method = 'POST',
    string $token = 'plivo_secret_token_test',
): \Illuminate\Testing\TestResponse {
    $fullUrl = "https://api.myconnect.test{$pathWithQuery}";
    $nonce = 'nonce-'.bin2hex(random_bytes(8));
    $sig = app(PlivoV3SignatureValidator::class)->computeSignature($method, $fullUrl, $nonce, $token, $params);

    $headers = [
        'X-Plivo-Signature-V3' => $sig,
        'X-Plivo-Signature-V3-Nonce' => $nonce,
    ];

    return strtoupper($method) === 'GET'
        ? $testCase->get($pathWithQuery, $headers)
        : $testCase->post($pathWithQuery, $params, $headers);
}

beforeEach(function () {
    config([
        'services.plivo.auth_token' => 'plivo_secret_token_test',
        'services.plivo.inbound_number' => '+918099990000',
        'services.plivo.outbound_number' => '+918012345678',
        'services.plivo.webhook_base_url' => 'https://api.myconnect.test',
        'services.plivo.inbound_ivr_max_retries' => 2,
    ]);
});

it('creates one inbound Call on valid signed answer webhook, handles duplicates safely, and rejects unauthorized requests', function () {
    Event::fake([CallUpdated::class]);

    $params = [
        'CallUUID' => 'inb-uuid-100',
        'From' => '919876543210',
        'To' => '+918099990000',
        'Direction' => 'inbound',
        'CallStatus' => 'ringing',
    ];

    // Invalid & missing signatures rejected with 403
    $this->post('/webhooks/plivo/inbound/answer', $params)->assertStatus(403);
    $this->post('/webhooks/plivo/inbound/answer', $params, [
        'X-Plivo-Signature-V3' => 'forged',
        'X-Plivo-Signature-V3-Nonce' => 'nonce-1',
    ])->assertStatus(403);

    // Wrong inbound To number rejected with 403
    postSignedInboundWebhook($this, '/webhooks/plivo/inbound/answer', array_merge($params, [
        'To' => '+918000000001',
    ]))->assertStatus(403);

    // Destination override rejected with 403
    postSignedInboundWebhook($this, '/webhooks/plivo/inbound/answer', array_merge($params, [
        'destination' => '+919999999999',
    ]))->assertStatus(403);

    // Valid signed POST creates 1 Call with null branch/employee and valid IVR XML
    $res = postSignedInboundWebhook($this, '/webhooks/plivo/inbound/answer', $params);
    $res->assertOk();
    expect($res->headers->get('Content-Type'))->toContain('application/xml')
        ->and($res->getContent())->toContain('<GetInput')
        ->and($res->getContent())->toContain('Welcome to MY CONNECT. Please enter your employee extension.')
        ->and($res->getContent())->toContain('/webhooks/plivo/inbound/extension?call_id=')
        ->and($res->getContent())->toContain('<Redirect');

    $call = Call::withoutGlobalScopes()->firstOrFail();
    expect($call->direction)->toBe(CallDirection::Inbound)
        ->and($call->status)->toBe(CallStatus::Connecting)
        ->and($call->branch_id)->toBeNull()
        ->and($call->employee_id)->toBeNull()
        ->and($call->provider_inbound_call_uuid)->toBe('inb-uuid-100')
        ->and($call->customer_leg_uuid)->toBe('inb-uuid-100')
        ->and($call->counterparty_phone)->toBe('+919876543210')
        ->and($call->answered_at)->toBeNull()
        ->and($call->disposition_required)->toBeFalse();

    // Duplicate answer webhook creates NO duplicate Call or WebhookEvent
    $dup = postSignedInboundWebhook($this, '/webhooks/plivo/inbound/answer', $params);
    $dup->assertOk();
    expect(Call::withoutGlobalScopes()->count())->toBe(1)
        ->and(WebhookEvent::where('unique_key', 'plivo:inbound:answer:inb-uuid-100')->count())->toBe(1);

    // Signed GET answer works for another call UUID
    $getPath = '/webhooks/plivo/inbound/answer?CallUUID=inb-uuid-101&From=%2B919811122233&To=%2B918099990000&Direction=inbound';
    postSignedInboundWebhook($this, $getPath, [], 'GET')->assertOk();
    expect(Call::withoutGlobalScopes()->count())->toBe(2);

    Event::assertDispatched(CallUpdated::class, 2);
});

it('handles invalid digits, unknown extensions, and IVR timeouts with bounded retries then routes to organization queue', function () {
    Event::fake([MissedCallCreated::class]);

    $answer = postSignedInboundWebhook($this, '/webhooks/plivo/inbound/answer', [
        'CallUUID' => 'inb-ivr-retry-1',
        'From' => '+919812345678',
        'To' => '+918099990000',
        'Direction' => 'inbound',
    ])->assertOk();

    $call = Call::withoutGlobalScopes()->firstOrFail();

    // Attempt 1: unknown extension 999 -> retries without revealing employee info
    $attempt1 = postSignedInboundWebhook($this, "/webhooks/plivo/inbound/extension?call_id={$call->id}", [
        'CallUUID' => 'inb-ivr-retry-1',
        'Digits' => '999',
    ])->assertOk();
    expect($attempt1->getContent())->toContain('<GetInput')
        ->and($call->fresh()->ivr_attempts)->toBe(1)
        ->and(FollowUp::withoutGlobalScopes()->count())->toBe(0);

    // Attempt 2: IVR timeout (redirect fallback) -> second retry
    $attempt2 = postSignedInboundWebhook($this, "/webhooks/plivo/inbound/extension?call_id={$call->id}&ivr_timeout=1", [
        'CallUUID' => 'inb-ivr-retry-1',
    ])->assertOk();
    expect($attempt2->getContent())->toContain('<GetInput')
        ->and($call->fresh()->ivr_attempts)->toBe(2)
        ->and(FollowUp::withoutGlobalScopes()->count())->toBe(0);

    // Attempt 3: malformed/empty input exceeds bounded max retries (2) -> organization queue callback
    $attempt3 = postSignedInboundWebhook($this, "/webhooks/plivo/inbound/extension?call_id={$call->id}", [
        'CallUUID' => 'inb-ivr-retry-1',
        'Digits' => '*#',
    ])->assertOk();
    expect($attempt3->getContent())->toContain('<Speak')
        ->and($attempt3->getContent())->toContain('<Hangup')
        ->and($call->fresh()->status)->toBe(CallStatus::Unanswered)
        ->and($call->fresh()->branch_id)->toBeNull();

    $fu = FollowUp::withoutGlobalScopes()->firstOrFail();
    expect($fu->branch_id)->toBeNull()
        ->and($fu->assigned_to)->toBeNull()
        ->and($fu->queue)->toBe(FollowUpQueue::Organization)
        ->and($fu->reason)->toBe(FollowUpReason::MissedCall)
        ->and($fu->callback_phone)->toBe('+919812345678')
        ->and($fu->customer_id)->toBeNull()
        ->and($fu->source_call_id)->toBe($call->id);

    Event::assertDispatched(MissedCallCreated::class, 1);
});

it('routes available employee to Dial XML using server-resolved phone and authorized CRM match without exposing CRM PII in XML', function () {
    Event::fake([CallUpdated::class, InboundCallReceived::class]);

    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create([
        'branch_id' => $branch->id,
        'extension' => '101',
        'registered_phone' => '+919000000101',
        'availability' => Availability::Available,
    ]);
    $customer = Customer::factory()->create([
        'branch_id' => $branch->id,
        'name' => 'Priya Nair',
        'phone' => '+919876543210',
    ]);
    $lead = Lead::factory()->create([
        'branch_id' => $branch->id,
        'customer_id' => $customer->id,
        'assigned_to' => $emp->id,
    ]);

    postSignedInboundWebhook($this, '/webhooks/plivo/inbound/answer', [
        'CallUUID' => 'inb-route-101',
        'From' => '+919876543210',
        'To' => '+918099990000',
        'Direction' => 'inbound',
    ])->assertOk();

    $call = Call::withoutGlobalScopes()->firstOrFail();

    // Caller override parameter rejected
    postSignedInboundWebhook($this, "/webhooks/plivo/inbound/extension?call_id={$call->id}", [
        'CallUUID' => 'inb-route-101',
        'Digits' => '101',
        'registered_phone' => '+919999999999',
    ])->assertStatus(403);

    $res = postSignedInboundWebhook($this, "/webhooks/plivo/inbound/extension?call_id={$call->id}", [
        'CallUUID' => 'inb-route-101',
        'Digits' => '101',
    ])->assertOk();

    expect($res->getContent())
        ->toContain('<Dial')
        ->toContain('callerId="+918012345678"')
        ->toContain('<Number>+919000000101</Number>')
        ->toContain("action=\"https://api.myconnect.test/webhooks/plivo/inbound/dial-result?call_id={$call->id}\"")
        ->toContain("callbackUrl=\"https://api.myconnect.test/webhooks/plivo/inbound/dial-callback?call_id={$call->id}\"")
        ->not->toContain('Priya Nair')
        ->not->toContain($emp->name);

    $fresh = $call->fresh();
    expect($fresh->branch_id)->toBe($branch->id)
        ->and($fresh->employee_id)->toBe($emp->id)
        ->and($fresh->customer_id)->toBe($customer->id)
        ->and($fresh->lead_id)->toBe($lead->id)
        ->and($fresh->status)->toBe(CallStatus::Connecting)
        ->and($fresh->answered_at)->toBeNull()
        ->and($fresh->disposition_required)->toBeFalse();

    Event::assertDispatched(InboundCallReceived::class, 1);

    // Duplicate extension webhook before dial progression returns deterministic Dial without duplicating reservations
    $dupDial = postSignedInboundWebhook($this, "/webhooks/plivo/inbound/extension?call_id={$call->id}", [
        'CallUUID' => 'inb-route-101',
        'Digits' => '101',
    ])->assertOk();
    expect($dupDial->getContent())->toContain('<Number>+919000000101</Number>')
        ->and(Call::withoutGlobalScopes()->count())->toBe(1);
});

it('routes unavailable, disabled, and ineligible employees to branch/organization queues and busy employees without dialing', function () {
    $branch = Branch::factory()->create();

    // 1. Unavailable employee -> branch queue (assigned_to = null, queue = branch)
    $unavailEmp = User::factory()->employee()->create([
        'branch_id' => $branch->id,
        'extension' => '102',
        'availability' => Availability::Unavailable,
    ]);

    postSignedInboundWebhook($this, '/webhooks/plivo/inbound/answer', [
        'CallUUID' => 'inb-unavail-1',
        'From' => '+919822223333',
        'To' => '+918099990000',
    ])->assertOk();
    $call1 = Call::withoutGlobalScopes()->where('provider_inbound_call_uuid', 'inb-unavail-1')->firstOrFail();

    $res1 = postSignedInboundWebhook($this, "/webhooks/plivo/inbound/extension?call_id={$call1->id}", [
        'CallUUID' => 'inb-unavail-1',
        'Digits' => '102',
    ])->assertOk();
    expect($res1->getContent())->not->toContain('<Dial')
        ->and($call1->fresh()->employee_id)->toBeNull()
        ->and($call1->fresh()->branch_id)->toBe($branch->id)
        ->and($call1->fresh()->status)->toBe(CallStatus::Unanswered);

    $fu1 = FollowUp::withoutGlobalScopes()->where('source_call_id', $call1->id)->firstOrFail();
    expect($fu1->branch_id)->toBe($branch->id)
        ->and($fu1->assigned_to)->toBeNull()
        ->and($fu1->queue)->toBe(FollowUpQueue::Branch);

    // 2. Disabled employee -> never dialed -> branch queue
    $disabledEmp = User::factory()->employee()->create([
        'branch_id' => $branch->id,
        'extension' => '103',
        'availability' => Availability::Available,
        'is_active' => false,
    ]);
    postSignedInboundWebhook($this, '/webhooks/plivo/inbound/answer', [
        'CallUUID' => 'inb-disabled-1',
        'From' => '+919822224444',
        'To' => '+918099990000',
    ])->assertOk();
    $call2 = Call::withoutGlobalScopes()->where('provider_inbound_call_uuid', 'inb-disabled-1')->firstOrFail();
    $res2 = postSignedInboundWebhook($this, "/webhooks/plivo/inbound/extension?call_id={$call2->id}", [
        'CallUUID' => 'inb-disabled-1',
        'Digits' => '103',
    ])->assertOk();
    expect($res2->getContent())->not->toContain('<Dial');
    expect(FollowUp::withoutGlobalScopes()->where('source_call_id', $call2->id)->firstOrFail()->queue)->toBe(FollowUpQueue::Branch);

    // 3. Employee with no valid branch -> routes to organization queue
    User::factory()->superAdmin()->create([
        'branch_id' => null,
        'extension' => '104',
        'availability' => Availability::Unavailable,
    ]);
    postSignedInboundWebhook($this, '/webhooks/plivo/inbound/answer', [
        'CallUUID' => 'inb-nobranch-1',
        'From' => '+919822225555',
        'To' => '+918099990000',
    ])->assertOk();
    $call3 = Call::withoutGlobalScopes()->where('provider_inbound_call_uuid', 'inb-nobranch-1')->firstOrFail();
    postSignedInboundWebhook($this, "/webhooks/plivo/inbound/extension?call_id={$call3->id}", [
        'CallUUID' => 'inb-nobranch-1',
        'Digits' => '104',
    ])->assertOk();
    $fu3 = FollowUp::withoutGlobalScopes()->where('source_call_id', $call3->id)->firstOrFail();
    expect($fu3->branch_id)->toBeNull()->and($fu3->queue)->toBe(FollowUpQueue::Organization);

    // 4. Busy employee (with active or unresolved call) -> NOT dialed, callback assigned to employee
    $busyEmp = User::factory()->employee()->create([
        'branch_id' => $branch->id,
        'extension' => '105',
        'availability' => Availability::Available,
    ]);
    Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $busyEmp->id,
        'status' => CallStatus::Answered,
    ]);

    postSignedInboundWebhook($this, '/webhooks/plivo/inbound/answer', [
        'CallUUID' => 'inb-busy-1',
        'From' => '+919822226666',
        'To' => '+918099990000',
    ])->assertOk();
    $call4 = Call::withoutGlobalScopes()->where('provider_inbound_call_uuid', 'inb-busy-1')->firstOrFail();
    $res4 = postSignedInboundWebhook($this, "/webhooks/plivo/inbound/extension?call_id={$call4->id}", [
        'CallUUID' => 'inb-busy-1',
        'Digits' => '105',
    ])->assertOk();
    expect($res4->getContent())->not->toContain('<Dial')
        ->and($call4->fresh()->status)->toBe(CallStatus::Busy)
        ->and($call4->fresh()->employee_id)->toBe($busyEmp->id);

    $fu4 = FollowUp::withoutGlobalScopes()->where('source_call_id', $call4->id)->firstOrFail();
    expect($fu4->assigned_to)->toBe($busyEmp->id)
        ->and($fu4->queue)->toBeNull();
});

it('prevents cross-branch, unauthorized same-branch, and ambiguous customer associations', function () {
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();

    $empA1 = User::factory()->employee()->create(['branch_id' => $branchA->id, 'extension' => '201', 'availability' => Availability::Available]);
    $empA2 = User::factory()->employee()->create(['branch_id' => $branchA->id, 'extension' => '202', 'availability' => Availability::Available]);

    // Cross-branch customer (Branch B) sharing phone
    Customer::factory()->create(['branch_id' => $branchB->id, 'phone' => '+919844400001']);
    // Same-branch customer belonging only to empA2 (colleague)
    $colleagueCustomer = Customer::factory()->create(['branch_id' => $branchA->id, 'phone' => '+919844400002']);
    Lead::factory()->create(['branch_id' => $branchA->id, 'customer_id' => $colleagueCustomer->id, 'assigned_to' => $empA2->id]);
    // Ambiguous duplicate phone in Branch A
    $dupC1 = Customer::factory()->create(['branch_id' => $branchA->id, 'phone' => '+919844400003']);
    $dupC2 = Customer::factory()->create(['branch_id' => $branchA->id, 'phone' => '+919844400003']);
    Lead::factory()->create(['branch_id' => $branchA->id, 'customer_id' => $dupC1->id, 'assigned_to' => $empA1->id]);
    Lead::factory()->create(['branch_id' => $branchA->id, 'customer_id' => $dupC2->id, 'assigned_to' => $empA1->id]);

    foreach ([
        ['uuid' => 'c-cross', 'phone' => '+919844400001'],
        ['uuid' => 'c-colleague', 'phone' => '+919844400002'],
        ['uuid' => 'c-ambig', 'phone' => '+919844400003'],
    ] as $case) {
        postSignedInboundWebhook($this, '/webhooks/plivo/inbound/answer', [
            'CallUUID' => $case['uuid'],
            'From' => $case['phone'],
            'To' => '+918099990000',
        ])->assertOk();
        $c = Call::withoutGlobalScopes()->where('provider_inbound_call_uuid', $case['uuid'])->firstOrFail();

        // Route each to empA1 (reset status between checks so empA1 isn't busy)
        postSignedInboundWebhook($this, "/webhooks/plivo/inbound/extension?call_id={$c->id}", [
            'CallUUID' => $case['uuid'],
            'Digits' => '201',
        ])->assertOk();

        expect($c->fresh()->customer_id)->toBeNull();
        expect($c->fresh()->counterparty_phone)->toBe($case['phone']);

        $c->forceFill(['status' => CallStatus::Ended, 'b_leg_reconciled_at' => now()])->save();
    }
});
