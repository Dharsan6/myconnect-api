<?php

use App\Actions\FollowUp\UpdateFollowUpAction;
use App\Enums\Availability;
use App\Enums\CallDirection;
use App\Enums\CallInitiationState;
use App\Enums\CallStatus;
use App\Enums\Disposition;
use App\Enums\FollowUpQueue;
use App\Enums\FollowUpReason;
use App\Enums\FollowUpStatus;
use App\Events\CallDispositionRequired;
use App\Events\CallUpdated;
use App\Events\FollowUpChanged;
use App\Events\InboundCallReceived;
use App\Events\LeadAssigned;
use App\Jobs\ProcessPlivoWebhookEvent;
use App\Jobs\StartPlivoCall;
use App\Models\Branch;
use App\Models\Call;
use App\Models\Customer;
use App\Models\FollowUp;
use App\Models\Lead;
use App\Models\Team;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Services\AssignFollowUp;
use App\Services\AssignLead;
use App\Services\SaveCallDisposition;
use App\Services\StartOutboundCall;
use App\Services\Telephony\PlivoV3SignatureValidator;
use App\Services\Telephony\ProcessPlivoCallWebhook;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Broadcasting\BroadcastEvent;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function signReverbWebhook(string $uri, array $params = []): array
{
    config([
        'services.plivo.auth_id' => 'MA_TEST_AUTH_ID',
        'services.plivo.auth_token' => 'test-plivo-auth-token',
        'services.plivo.webhook_base_url' => 'https://webhooks.myconnect.test',
    ]);

    $nonce = 'nonce-b10-12345';
    $signature = app(PlivoV3SignatureValidator::class)->computeSignature(
        'POST',
        'https://webhooks.myconnect.test'.$uri,
        $nonce,
        'test-plivo-auth-token',
        $params,
    );

    return [
        'X-Plivo-Signature-V3' => $signature,
        'X-Plivo-Signature-V3-Nonce' => $nonce,
    ];
}

function pushedBroadcastEvents(): \Illuminate\Support\Collection
{
    return collect(Queue::pushedJobs()[BroadcastEvent::class] ?? [])
        ->map(fn (array $entry) => $entry['job']->event);
}

it('configures all five realtime events with ShouldBroadcast, exact names, private channels, id-only payloads, and retry properties', function () {
    config(['broadcasting.default' => 'reverb']);

    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create(['branch_id' => $branch->id]);
    $customer = Customer::factory()->create(['branch_id' => $branch->id, 'name' => 'Confidential Name', 'phone' => '+919876543210']);
    $lead = Lead::factory()->create(['branch_id' => $branch->id, 'customer_id' => $customer->id, 'assigned_to' => $emp->id]);
    $followUp = FollowUp::factory()->create([
        'branch_id' => $branch->id,
        'assigned_to' => $emp->id,
        'queue' => null,
        'lead_id' => $lead->id,
        'customer_id' => $customer->id,
        'notes' => 'Sensitive private notes',
    ]);
    $call = Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $emp->id,
        'lead_id' => $lead->id,
        'customer_id' => $customer->id,
        'status' => CallStatus::Answered,
        'disposition_required' => true,
        'disposition_saved_at' => null,
        'counterparty_phone' => '+919876543210',
        'notes' => 'Sensitive call notes',
    ]);

    $events = [
        [new CallUpdated($call), 'call.updated', (string) $call->id],
        [new CallDispositionRequired($call), 'call.disposition_required', (string) $call->id],
        [new FollowUpChanged($followUp, 'updated'), 'follow_up.changed', (string) $followUp->id],
        [new LeadAssigned($lead, $emp->id), 'lead.assigned', (string) $lead->id],
        [new InboundCallReceived($call), 'inbound.alert', (string) $call->id],
    ];

    foreach ($events as [$event, $expectedName, $expectedId]) {
        expect($event)->toBeInstanceOf(ShouldBroadcast::class)
            ->and($event->broadcastAs())->toBe($expectedName)
            ->and($event->broadcastWith())->toBe(['id' => $expectedId])
            ->and(array_keys($event->broadcastWith()))->toBe(['id'])
            ->and($event->broadcastWhen())->toBeTrue()
            ->and($event->tries)->toBe(3)
            ->and($event->backoff)->toBe([5, 30])
            ->and($event->afterCommit)->toBeTrue();

        $channels = $event->broadcastOn();
        expect($channels)->toHaveCount(1)
            ->and($channels[0]->name)->toBe("private-employee.{$emp->id}");
    }
});

it('queues broadcasts on call reservation, StartPlivoCall, webhooks, disposition save, follow-up flows, lead assign, and inbound alert without leaking PII or duplicates', function () {
    config([
        'broadcasting.default' => 'reverb',
        'services.plivo.inbound_number' => '+918099990000',
        'services.plivo.outbound_number' => '+918088880000',
    ]);
    Queue::fake();

    $branch = Branch::factory()->create();
    $team = Team::factory()->create(['branch_id' => $branch->id]);
    $leader = User::factory()->teamLeader()->create(['branch_id' => $branch->id, 'team_id' => $team->id]);
    $emp = User::factory()->employee()->create([
        'branch_id' => $branch->id,
        'team_id' => $team->id,
        'extension' => '101',
        'availability' => Availability::Available,
        'registered_phone' => '+919000000101',
    ]);
    $peer = User::factory()->employee()->create([
        'branch_id' => $branch->id,
        'team_id' => $team->id,
        'extension' => '102',
    ]);

    $customer = Customer::factory()->create(['branch_id' => $branch->id, 'phone' => '+919876543210']);
    $lead = Lead::factory()->create(['branch_id' => $branch->id, 'customer_id' => $customer->id, 'assigned_to' => $peer->id]);

    // 1. Lead assignment -> lead.assigned to emp
    app(AssignLead::class)->execute($lead, $emp);

    // 2. Outbound call reservation -> call.updated to emp (NOT duplicated on idempotent retry)
    $clientReqId = (string) Str::uuid();
    $reserved = app(StartOutboundCall::class)->execute($emp, $clientReqId, $lead->id);
    $call = $reserved['call'];
    app(StartOutboundCall::class)->execute($emp, $clientReqId, $lead->id);

    // Execute StartPlivoCall job cleanly -> queued call.updated (Connecting)
    (new StartPlivoCall($call->id))->handle(app(\App\Contracts\PlivoClient::class));

    // 3. Connected customer webhook -> call.updated + call.disposition_required (duplicate webhook ignored)
    $cbUri = "/webhooks/plivo/outbound/dial-callback?call_id={$call->id}";
    $cbParams = [
        'DialAction' => 'answer',
        'DialALegUUID' => 'a-leg-b10',
        'DialBLegUUID' => 'b-leg-b10',
        'DialBLegStatus' => 'in-progress',
    ];
    $headers = signReverbWebhook($cbUri, $cbParams);
    $this->post($cbUri, $cbParams, $headers)->assertOk();
    $this->post($cbUri, $cbParams, $headers)->assertOk(); // duplicate

    /** @var WebhookEvent $whEvent */
    $whEvent = WebhookEvent::query()->firstOrFail();
    (new ProcessPlivoWebhookEvent($whEvent->id))->handle(app(ProcessPlivoCallWebhook::class));
    (new ProcessPlivoWebhookEvent($whEvent->id))->handle(app(ProcessPlivoCallWebhook::class)); // duplicate

    // End the connected outbound call cleanly so $emp becomes free for step 6 inbound routing
    $hangupParams = ['DialAction' => 'hangup', 'DialALegUUID' => 'a-leg-b10', 'DialBLegUUID' => 'b-leg-b10', 'DialBLegStatus' => 'completed', 'DialBLegDuration' => '30'];
    $this->post($cbUri, $hangupParams, signReverbWebhook($cbUri, $hangupParams))->assertOk();
    $hangupEvent = WebhookEvent::query()->latest('id')->firstOrFail();
    (new ProcessPlivoWebhookEvent($hangupEvent->id))->handle(app(ProcessPlivoCallWebhook::class));

    // 4. Disposition with callback_requested via REST API -> call.updated + follow_up.changed (created)
    \Laravel\Sanctum\Sanctum::actingAs($emp);
    $this->putJson("/api/v1/calls/{$call->id}/disposition", [
        'disposition' => Disposition::CallbackRequested->value,
        'notes' => 'Call back tomorrow',
        'callback_at' => CarbonImmutable::now('UTC')->addDay()->toIso8601String(),
    ])->assertOk();

    $followUp = FollowUp::withoutGlobalScopes()->where('source_call_id', $call->id)->firstOrFail();

    // 5. Follow-up reschedule via REST API + authorized reassignment -> follow_up.changed
    $this->patchJson("/api/v1/follow-ups/{$followUp->id}", [
        'action' => 'reschedule',
        'due_at' => CarbonImmutable::now('UTC')->addDays(2)->toIso8601String(),
    ])->assertOk();
    app(AssignFollowUp::class)->execute($followUp->fresh(), $peer, $leader);

    // Unauthorized reassignment by employee must fail cleanly
    expect(fn () => app(AssignFollowUp::class)->execute($followUp->fresh(), $emp, $emp))
        ->toThrow(AuthorizationException::class);

    // 6. Inbound call routing -> inbound.alert + call.updated
    $inbUri = '/webhooks/plivo/inbound/answer';
    $inbParams = ['CallUUID' => 'b10-inb-1', 'From' => '+919876543210', 'To' => '+918099990000'];
    $this->post($inbUri, $inbParams, signReverbWebhook($inbUri, $inbParams))->assertOk();
    $inbCall = Call::withoutGlobalScopes()->where('provider_inbound_call_uuid', 'b10-inb-1')->firstOrFail();

    $extUri = "/webhooks/plivo/inbound/extension?call_id={$inbCall->id}";
    $extParams = ['CallUUID' => 'b10-inb-1', 'Digits' => '101'];
    $this->post($extUri, $extParams, signReverbWebhook($extUri, $extParams))->assertOk();

    $events = pushedBroadcastEvents();
    $names = $events->map(fn ($ev) => $ev->broadcastAs())->values()->all();

    expect($names)->toContain('lead.assigned')
        ->toContain('call.updated')
        ->toContain('call.disposition_required')
        ->toContain('follow_up.changed')
        ->toContain('inbound.alert');

    // Confirm only 1 call.disposition_required and 1 lead.assigned pushed (no duplicates)
    expect($events->filter(fn ($e) => $e->broadcastAs() === 'call.disposition_required')->count())->toBe(1)
        ->and($events->filter(fn ($e) => $e->broadcastAs() === 'lead.assigned')->count())->toBe(1)
        ->and($events->filter(fn ($e) => $e->broadcastAs() === 'inbound.alert')->count())->toBe(1);
});

it('does not broadcast rolled-back changes or unassigned branch/organization queue records', function () {
    config(['broadcasting.default' => 'reverb']);
    Queue::fake();

    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create(['branch_id' => $branch->id]);
    $lead = Lead::factory()->create(['branch_id' => $branch->id, 'assigned_to' => $emp->id]);

    // Rollback must emit zero broadcasts (services use DB::afterCommit)
    try {
        DB::transaction(function () use ($lead, $emp): void {
            DB::afterCommit(static fn () => LeadAssigned::dispatch($lead, $emp->id));

            throw new RuntimeException('Simulated DB rollback');
        });
    } catch (RuntimeException) {
    }

    expect(pushedBroadcastEvents())->toBeEmpty();

    // Unassigned branch & organization queue follow-ups must NOT broadcast
    $branchQueueFollowUp = FollowUp::factory()->create([
        'branch_id' => $branch->id,
        'assigned_to' => null,
        'queue' => FollowUpQueue::Branch,
        'reason' => FollowUpReason::MissedCall,
        'status' => FollowUpStatus::Scheduled,
    ]);
    $orgQueueFollowUp = FollowUp::factory()->create([
        'branch_id' => null,
        'assigned_to' => null,
        'queue' => FollowUpQueue::Organization,
        'reason' => FollowUpReason::MissedCall,
        'status' => FollowUpStatus::Scheduled,
    ]);

    FollowUpChanged::dispatch($branchQueueFollowUp, 'created');
    FollowUpChanged::dispatch($orgQueueFollowUp, 'created');

    expect(pushedBroadcastEvents())->toBeEmpty();
});

it('dispatches call.disposition_required when an inbound connected call ends and revokes tokens when user is deactivated', function () {
    config(['broadcasting.default' => 'reverb']);
    Queue::fake();

    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create([
        'branch_id' => $branch->id,
        'availability' => Availability::OnACall,
        'is_active' => true,
    ]);
    $emp->createToken('android-app');
    expect($emp->tokens()->count())->toBe(1);

    $inbound = Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $emp->id,
        'direction' => CallDirection::Inbound,
        'status' => CallStatus::Answered,
        'provider_inbound_call_uuid' => 'inbound-aleg-b11-check',
        'employee_leg_uuid' => 'inbound-bleg-b11-check',
        'disposition_required' => false,
        'disposition_saved_at' => null,
    ]);

    $webhook = WebhookEvent::query()->create([
        'provider' => 'plivo',
        'unique_key' => 'plivo:inbound:dial-result:b11-check',
        'payload' => [
            'handler' => 'inbound-dial-result',
            'DialALegUUID' => 'inbound-aleg-b11-check',
            'DialBLegUUID' => 'inbound-bleg-b11-check',
            'DialStatus' => 'completed',
            'DialBLegDuration' => '25',
        ],
    ]);

    app(ProcessPlivoCallWebhook::class)->processEvent($webhook->id);

    expect($inbound->fresh()->disposition_required)->toBeTrue()
        ->and(pushedBroadcastEvents()->filter(fn ($e) => $e instanceof CallDispositionRequired && $e->call->id === $inbound->id)->count())->toBe(1);

    // Deactivating the user must immediately revoke Sanctum tokens and prevent new broadcasts
    $emp->update(['is_active' => false]);
    expect($emp->tokens()->count())->toBe(0);

    CallUpdated::dispatch($inbound->fresh());
    expect(pushedBroadcastEvents()->filter(fn ($e) => $e instanceof CallUpdated && $e->call->id === $inbound->id)->count())->toBe(1); // Only the 1 from processEvent before deactivation
});
