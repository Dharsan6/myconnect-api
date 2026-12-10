<?php

use App\Enums\Availability;
use App\Enums\CallDirection;
use App\Enums\CallStatus;
use App\Enums\Disposition;
use App\Enums\FollowUpQueue;
use App\Enums\FollowUpReason;
use App\Enums\FollowUpStatus;
use App\Enums\InteractionType;
use App\Events\CallDispositionRequired;
use App\Events\FollowUpChanged;
use App\Events\MissedCallCreated;
use App\Models\Branch;
use App\Models\Call;
use App\Models\Customer;
use App\Models\FollowUp;
use App\Models\Interaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function postSignedInboundLifecycle(
    $testCase,
    string $pathWithQuery,
    array $params = [],
): \Illuminate\Testing\TestResponse {
    $fullUrl = "https://api.myconnect.test{$pathWithQuery}";
    $nonce = 'nonce-'.bin2hex(random_bytes(8));
    $sig = app(\App\Services\Telephony\PlivoV3SignatureValidator::class)
        ->computeSignature('POST', $fullUrl, $nonce, 'plivo_secret_token_test', $params);

    return $testCase->post($pathWithQuery, $params, [
        'X-Plivo-Signature-V3' => $sig,
        'X-Plivo-Signature-V3-Nonce' => $nonce,
    ]);
}

beforeEach(function () {
    config([
        'services.plivo.auth_token' => 'plivo_secret_token_test',
        'services.plivo.inbound_number' => '+918099990000',
        'services.plivo.outbound_number' => '+918012345678',
        'services.plivo.webhook_base_url' => 'https://api.myconnect.test',
    ]);
});

it('completes connected inbound call, blocks outbound calls until customerless disposition is saved, and updates ActivityMetrics accurately', function () {
    Event::fake([CallDispositionRequired::class]);

    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create([
        'branch_id' => $branch->id,
        'extension' => '101',
        'availability' => Availability::Available,
        'registered_phone' => '+919000000101',
    ]);

    // 1. Caller reaches IVR & dials 101 -> still Connecting, answered_at null
    postSignedInboundLifecycle($this, '/webhooks/plivo/inbound/answer', [
        'CallUUID' => 'inb-conn-1',
        'From' => '+919876543210',
        'To' => '+918099990000',
        'Direction' => 'inbound',
    ])->assertOk();

    $call = Call::withoutGlobalScopes()->firstOrFail();
    postSignedInboundLifecycle($this, "/webhooks/plivo/inbound/extension?call_id={$call->id}", [
        'CallUUID' => 'inb-conn-1',
        'Digits' => '101',
    ])->assertOk();

    // Re-check before employee answers: ActivityMetrics answered_calls must be 0
    Sanctum::actingAs($emp);
    $this->getJson('/api/v1/me/activity?range=today')
        ->assertOk()
        ->assertJsonPath('counts.outbound_calls', 0)
        ->assertJsonPath('counts.answered_calls', 0);

    // 2. Employee answers inbound call -> Answered, employee_leg_uuid saved, disposition_required = true
    postSignedInboundLifecycle($this, "/webhooks/plivo/inbound/dial-callback?call_id={$call->id}", [
        'DialAction' => 'answer',
        'DialALegUUID' => 'inb-conn-1',
        'DialBLegUUID' => 'emp-b-leg-1',
        'DialBLegStatus' => 'in-progress',
    ])->assertOk();

    $fresh = $call->fresh();
    expect($fresh->status)->toBe(CallStatus::Answered)
        ->and($fresh->employee_leg_uuid)->toBe('emp-b-leg-1')
        ->and($fresh->answered_at)->not->toBeNull()
        ->and($fresh->disposition_required)->toBeTrue();

    Event::assertDispatched(CallDispositionRequired::class, 1);

    // 3. Call ends cleanly via dial-result
    postSignedInboundLifecycle($this, "/webhooks/plivo/inbound/dial-result?call_id={$call->id}", [
        'DialALegUUID' => 'inb-conn-1',
        'DialBLegUUID' => 'emp-b-leg-1',
        'DialStatus' => 'completed',
        'DialBLegDuration' => '64',
    ])->assertOk();

    $ended = $call->fresh();
    expect($ended->status)->toBe(CallStatus::Ended)
        ->and($ended->ended_at)->not->toBeNull()
        ->and($ended->duration_seconds)->toBe(64)
        ->and($ended->disposition_required)->toBeTrue()
        ->and(FollowUp::withoutGlobalScopes()->count())->toBe(0);

    // 4. Outbound call is BLOCKED with 409 DISPOSITION_REQUIRED until inbound disposition is saved
    $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('pending_call_id', (string) $call->id);
    $this->getJson('/api/v1/me/today')->assertOk()->assertJsonPath('pending_outcome.id', (string) $call->id);
    $this->getJson('/api/v1/calls?disposition=pending')->assertOk()->assertJsonPath('data.0.id', (string) $call->id);

    $this->postJson('/api/v1/calls', [
        'phone' => '+919811122233',
        'client_request_id' => (string) Str::uuid(),
    ])->assertStatus(409)
        ->assertJsonPath('error.code', 'DISPOSITION_REQUIRED')
        ->assertJsonPath('error.details.pending_call_id', (string) $call->id);

    // 5. Submit disposition for customerless inbound call -> preserves Interaction & unlocks outbound calling!
    $this->putJson("/api/v1/calls/{$call->id}/disposition", [
        'disposition' => Disposition::Converted->value,
        'notes' => 'Inbound caller converted.',
    ])->assertOk()->assertJsonPath('disposition', 'converted');

    expect(Interaction::withoutGlobalScopes()->where('call_id', $call->id)->whereNull('customer_id')->count())->toBe(1);

    // Inbound call never inflates outbound_calls, counts as answered + conversion
    $this->getJson('/api/v1/me/activity?range=today')
        ->assertOk()
        ->assertJsonPath('counts.outbound_calls', 0)
        ->assertJsonPath('counts.answered_calls', 1)
        ->assertJsonPath('counts.conversions', 1);

    // Saved disposition cannot be overwritten by a late duplicate webhook
    postSignedInboundLifecycle($this, "/webhooks/plivo/inbound/dial-result?call_id={$call->id}", [
        'DialALegUUID' => 'inb-conn-1',
        'DialBLegUUID' => 'emp-b-leg-1',
        'DialStatus' => 'completed',
    ])->assertOk();
    expect($call->fresh()->disposition)->toBe(Disposition::Converted);

    // Outbound call now succeeds!
    $this->postJson('/api/v1/calls', [
        'phone' => '+919811122233',
        'client_request_id' => (string) Str::uuid(),
    ])->assertStatus(201);
});

it('creates exactly one missed-call follow-up on unanswered dial-result, rejects duplicates, and rolls back cleanly on DB failure', function () {
    Event::fake([MissedCallCreated::class, FollowUpChanged::class]);

    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create([
        'branch_id' => $branch->id,
        'extension' => '101',
        'availability' => Availability::Available,
    ]);

    postSignedInboundLifecycle($this, '/webhooks/plivo/inbound/answer', [
        'CallUUID' => 'inb-missed-1',
        'From' => '+919876500001',
        'To' => '+918099990000',
    ])->assertOk();
    $call = Call::withoutGlobalScopes()->firstOrFail();
    postSignedInboundLifecycle($this, "/webhooks/plivo/inbound/extension?call_id={$call->id}", [
        'CallUUID' => 'inb-missed-1',
        'Digits' => '101',
    ])->assertOk();

    // Failed FollowUp creation rolls back call terminal transition cleanly and clears last_dispatched_at for recovery
    $shouldFailFollowUp = true;
    FollowUp::creating(function () use (&$shouldFailFollowUp): void {
        if ($shouldFailFollowUp) {
            throw new RuntimeException('Simulated FollowUp insert error');
        }
    });

    try {
        postSignedInboundLifecycle($this, "/webhooks/plivo/inbound/dial-result?call_id={$call->id}", [
            'DialALegUUID' => 'inb-missed-1',
            'DialStatus' => 'no-answer',
        ])->assertOk();
    } finally {
        $shouldFailFollowUp = false;
        FollowUp::flushEventListeners();
    }

    $failedEvent = \App\Models\WebhookEvent::where('unique_key', 'plivo:inbound:dial-result:inb-missed-1:none:no-answer')->firstOrFail();
    expect($call->fresh()->status)->toBe(CallStatus::Connecting)
        ->and(FollowUp::withoutGlobalScopes()->count())->toBe(0)
        ->and($failedEvent->processed_at)->toBeNull()
        ->and($failedEvent->last_dispatched_at)->toBeNull();
    Event::assertNotDispatched(MissedCallCreated::class);

    // Retry delivery recovers the unprocessed WebhookEvent and creates exactly 1 missed-call FollowUp
    postSignedInboundLifecycle($this, "/webhooks/plivo/inbound/dial-result?call_id={$call->id}", [
        'DialALegUUID' => 'inb-missed-1',
        'DialStatus' => 'no-answer',
    ])->assertOk();

    // Duplicate delivery creates NO extra FollowUp or events
    postSignedInboundLifecycle($this, "/webhooks/plivo/inbound/dial-result?call_id={$call->id}", [
        'DialALegUUID' => 'inb-missed-1',
        'DialStatus' => 'no-answer',
    ])->assertOk();

    $fresh = $call->fresh();
    expect($fresh->status)->toBe(CallStatus::Unanswered)
        ->and($fresh->disposition_required)->toBeFalse()
        ->and(FollowUp::withoutGlobalScopes()->count())->toBe(1);

    $fu = FollowUp::withoutGlobalScopes()->firstOrFail();
    expect($fu->assigned_to)->toBe($emp->id)
        ->and($fu->reason)->toBe(FollowUpReason::MissedCall)
        ->and($fu->status)->toBe(FollowUpStatus::Scheduled);

    Event::assertDispatched(MissedCallCreated::class, 1);
    Event::assertDispatched(FollowUpChanged::class, 1);

    // Employee can see & complete the missed-call follow-up via existing CRM API
    Sanctum::actingAs($emp);
    $this->getJson('/api/v1/follow-ups')->assertOk()->assertJsonPath('data.0.id', (string) $fu->id);
    $this->patchJson("/api/v1/follow-ups/{$fu->id}", ['action' => 'complete'])->assertOk();
    expect($fu->fresh()->status)->toBe(FollowUpStatus::Completed);
});

it('reconciles premature missed-call callback if delayed employee answer evidence arrives and handles hangup in IVR', function () {
    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create([
        'branch_id' => $branch->id,
        'extension' => '101',
        'availability' => Availability::Available,
    ]);

    // Case 1: Caller hangs up during IVR before entering extension -> organization intake queue
    postSignedInboundLifecycle($this, '/webhooks/plivo/inbound/answer', [
        'CallUUID' => 'inb-ivr-drop',
        'From' => '+919876511111',
        'To' => '+918099990000',
    ])->assertOk();
    $ivrCall = Call::withoutGlobalScopes()->where('provider_inbound_call_uuid', 'inb-ivr-drop')->firstOrFail();

    postSignedInboundLifecycle($this, "/webhooks/plivo/inbound/hangup?call_id={$ivrCall->id}", [
        'CallUUID' => 'inb-ivr-drop',
        'CallStatus' => 'completed',
    ])->assertOk();

    $ivrFu = FollowUp::withoutGlobalScopes()->where('source_call_id', $ivrCall->id)->firstOrFail();
    expect($ivrFu->queue)->toBe(FollowUpQueue::Organization)
        ->and($ivrFu->branch_id)->toBeNull();

    // Case 2: Premature dial-result(no-answer) followed by delayed dial-callback(answer) ->
    // removes inconsistent missed-call FollowUp, ends as Ended with disposition_required = true!
    postSignedInboundLifecycle($this, '/webhooks/plivo/inbound/answer', [
        'CallUUID' => 'inb-delay-ans',
        'From' => '+919876522222',
        'To' => '+918099990000',
    ])->assertOk();
    $delayCall = Call::withoutGlobalScopes()->where('provider_inbound_call_uuid', 'inb-delay-ans')->firstOrFail();
    postSignedInboundLifecycle($this, "/webhooks/plivo/inbound/extension?call_id={$delayCall->id}", [
        'CallUUID' => 'inb-delay-ans',
        'Digits' => '101',
    ])->assertOk();

    postSignedInboundLifecycle($this, "/webhooks/plivo/inbound/dial-result?call_id={$delayCall->id}", [
        'DialALegUUID' => 'inb-delay-ans',
        'DialStatus' => 'no-answer',
    ])->assertOk();

    expect(FollowUp::withoutGlobalScopes()->where('source_call_id', $delayCall->id)->count())->toBe(1);

    postSignedInboundLifecycle($this, "/webhooks/plivo/inbound/dial-callback?call_id={$delayCall->id}", [
        'DialAction' => 'answer',
        'DialALegUUID' => 'inb-delay-ans',
        'DialBLegUUID' => 'b-delay-emp',
        'DialBLegStatus' => 'in-progress',
    ])->assertOk();

    expect($delayCall->fresh()->status)->toBe(CallStatus::Ended)
        ->and($delayCall->fresh()->disposition_required)->toBeTrue()
        ->and(FollowUp::withoutGlobalScopes()->where('source_call_id', $delayCall->id)->count())->toBe(0);
});

it('restricts organization queue to super_admin and branch queue to branch_admin/super_admin', function () {
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();

    $superAdmin = User::factory()->superAdmin()->create();
    $branchAdminA = User::factory()->branchAdmin()->create(['branch_id' => $branchA->id]);
    $branchAdminB = User::factory()->branchAdmin()->create(['branch_id' => $branchB->id]);
    $empA = User::factory()->employee()->create(['branch_id' => $branchA->id]);

    $orgFollowUp = FollowUp::factory()->create([
        'branch_id' => null,
        'assigned_to' => null,
        'queue' => FollowUpQueue::Organization,
        'reason' => FollowUpReason::MissedCall,
        'customer_id' => null,
        'callback_phone' => '+919876599999',
    ]);

    $branchFollowUpA = FollowUp::factory()->create([
        'branch_id' => $branchA->id,
        'assigned_to' => null,
        'queue' => FollowUpQueue::Branch,
        'reason' => FollowUpReason::MissedCall,
        'customer_id' => null,
        'callback_phone' => '+919876588888',
    ]);

    // Employee sees NEITHER queue
    Sanctum::actingAs($empA);
    $this->getJson('/api/v1/follow-ups')->assertOk()->assertJsonCount(0, 'data');
    $this->patchJson("/api/v1/follow-ups/{$branchFollowUpA->id}", ['action' => 'complete'])->assertStatus(403);
    $this->patchJson("/api/v1/follow-ups/{$orgFollowUp->id}", ['action' => 'complete'])->assertStatus(404);

    // Branch B admin sees NEITHER Branch A nor organization queue
    Sanctum::actingAs($branchAdminB);
    $this->getJson('/api/v1/follow-ups')->assertOk()->assertJsonCount(0, 'data');
    $this->patchJson("/api/v1/follow-ups/{$branchFollowUpA->id}", ['action' => 'complete'])->assertStatus(404);
    $this->patchJson("/api/v1/follow-ups/{$orgFollowUp->id}", ['action' => 'complete'])->assertStatus(404);

    // Branch A admin sees Branch A queue only, NEVER organization queue
    Sanctum::actingAs($branchAdminA);
    $this->getJson('/api/v1/follow-ups')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', (string) $branchFollowUpA->id);
    $this->patchJson("/api/v1/follow-ups/{$orgFollowUp->id}", ['action' => 'complete'])->assertStatus(404);
    $this->patchJson("/api/v1/follow-ups/{$branchFollowUpA->id}", ['action' => 'complete'])->assertOk();

    // SuperAdmin sees & completes organization queue cleanly (writes Interaction with branch_id = null)
    Sanctum::actingAs($superAdmin);
    $listSuper = $this->getJson('/api/v1/follow-ups')->assertOk();
    expect(collect($listSuper->json('data'))->pluck('id'))->toContain((string) $orgFollowUp->id);

    $this->patchJson("/api/v1/follow-ups/{$orgFollowUp->id}", ['action' => 'complete'])->assertOk();
    expect(Interaction::withoutGlobalScopes()->where('follow_up_id', $orgFollowUp->id)->whereNull('branch_id')->count())->toBe(1);
});
