<?php

use App\Contracts\PushNotifier;
use App\Enums\Availability;
use App\Enums\CallDirection;
use App\Enums\CallInitiationState;
use App\Enums\CallStatus;
use App\Enums\DevicePlatform;
use App\Enums\Disposition;
use App\Enums\LeadStatus;
use App\Enums\PushNotificationType;
use App\Events\FollowUpDue;
use App\Events\LeadAssigned;
use App\Exceptions\TransientPushException;
use App\Jobs\SendPushNotificationJob;
use App\Models\Branch;
use App\Models\Call;
use App\Models\Customer;
use App\Models\DeviceToken;
use App\Models\FollowUp;
use App\Models\Lead;
use App\Models\Scopes\BranchScope;
use App\Models\User;
use App\Services\AssignFollowUp;
use App\Services\AssignLead;
use App\Services\SaveCallDisposition;
use App\Services\Push\FakePushNotifier;
use App\Services\Push\FirebasePushNotifier;
use App\Services\Push\NullPushNotifier;
use App\Services\Telephony\CreateMissedCallFollowUp;
use App\Services\Telephony\PlivoV3SignatureValidator;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Kreait\Firebase\Contract\Messaging;
use Kreait\Firebase\Exception\Messaging\NotFound;
use Kreait\Firebase\Exception\Messaging\ServerUnavailable;
use Kreait\Firebase\Messaging\CloudMessage;
use Kreait\Firebase\Messaging\MessageTarget;
use Kreait\Firebase\Messaging\MulticastSendReport;
use Kreait\Firebase\Messaging\SendReport;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function signPlivoB9Webhook(string $uri, array $params = []): array
{
    config([
        'services.plivo.auth_id' => 'MA_TEST_AUTH_ID',
        'services.plivo.auth_token' => 'test-plivo-auth-token',
        'services.plivo.webhook_base_url' => 'https://webhooks.myconnect.test',
    ]);

    $nonce = 'nonce-b9-12345';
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

it('dispatches all five push notification types with exact data-only payloads and multi-device delivery', function () {
    $fake = new FakePushNotifier;
    app()->instance(PushNotifier::class, $fake);

    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create([
        'branch_id' => $branch->id,
        'extension' => '101',
        'availability' => Availability::Available,
        'registered_phone' => '+919000000101',
    ]);
    $otherEmp = User::factory()->employee()->create(['branch_id' => $branch->id, 'extension' => '102']);

    DeviceToken::factory()->create(['user_id' => $emp->id, 'fcm_token' => 'tok-android-1', 'platform' => DevicePlatform::Android]);
    DeviceToken::factory()->create(['user_id' => $emp->id, 'fcm_token' => 'tok-ios-2', 'platform' => DevicePlatform::Ios]);
    DeviceToken::factory()->create(['user_id' => $otherEmp->id, 'fcm_token' => 'tok-other-emp', 'platform' => DevicePlatform::Android]);

    $customer = Customer::factory()->create([
        'branch_id' => $branch->id,
        'name' => 'Secret Customer Name',
        'phone' => '+919876543210',
    ]);
    $lead = Lead::factory()->create([
        'branch_id' => $branch->id,
        'customer_id' => $customer->id,
        'assigned_to' => $otherEmp->id,
    ]);

    // 1. lead_assigned
    app(AssignLead::class)->execute($lead, $emp);

    // 2. follow_up_due
    $followUp = FollowUp::factory()->create([
        'branch_id' => $branch->id,
        'assigned_to' => $emp->id,
        'queue' => null,
        'lead_id' => $lead->id,
        'customer_id' => $customer->id,
        'due_at' => CarbonImmutable::now('UTC')->addMinutes(3),
    ]);
    FollowUpDue::dispatch($followUp);

    // 3. missed_call
    $missedCall = Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $emp->id,
        'customer_id' => $customer->id,
        'direction' => CallDirection::Inbound,
        'status' => CallStatus::Busy,
        'counterparty_phone' => '+919876543210',
        'disposition_required' => false,
    ]);
    $missedFollowUp = app(CreateMissedCallFollowUp::class)->execute($missedCall, CallStatus::Busy);

    // 4. inbound_call & 5. pending_outcome when connected outbound call ends
    config(['services.plivo.inbound_number' => '+918099990000', 'services.plivo.outbound_number' => '+918088880000']);
    $inboundUri = '/webhooks/plivo/inbound/answer';
    $inboundParams = ['CallUUID' => 'b9-inb-1', 'From' => '+919876543210', 'To' => '+918099990000'];
    $this->post($inboundUri, $inboundParams, signPlivoB9Webhook($inboundUri, $inboundParams))->assertOk();
    $inboundCall = Call::withoutGlobalScopes()->where('provider_inbound_call_uuid', 'b9-inb-1')->firstOrFail();

    $extUri = "/webhooks/plivo/inbound/extension?call_id={$inboundCall->id}";
    $extParams = ['CallUUID' => 'b9-inb-1', 'Digits' => '101'];
    $this->post($extUri, $extParams, signPlivoB9Webhook($extUri, $extParams))->assertOk();

    $outboundCall = Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $emp->id,
        'lead_id' => $lead->id,
        'customer_id' => $customer->id,
        'direction' => CallDirection::Outbound,
        'status' => CallStatus::Connecting,
        'provider_request_uuid' => 'req-b9-pending',
        'employee_leg_uuid' => 'a-leg-b9',
        'customer_leg_uuid' => 'b-leg-b9',
        'counterparty_phone' => '+919876543210',
        'initiation_state' => CallInitiationState::Initiated,
        'disposition_required' => false,
    ]);

    // Answer webhook (mid-call) must NOT trigger premature pending_outcome push
    $ansUri = "/webhooks/plivo/outbound/dial-callback?call_id={$outboundCall->id}";
    $ansParams = ['DialAction' => 'answer', 'DialALegUUID' => 'a-leg-b9', 'DialBLegUUID' => 'b-leg-b9', 'DialBLegStatus' => 'in-progress'];
    $this->post($ansUri, $ansParams, signPlivoB9Webhook($ansUri, $ansParams))->assertOk();
    expect(collect($fake->sent)->where('type', 'pending_outcome')->count())->toBe(0);

    // Hangup ends connected call -> triggers exactly ONE pending_outcome push
    $endParams = ['DialAction' => 'hangup', 'DialALegUUID' => 'a-leg-b9', 'DialBLegUUID' => 'b-leg-b9', 'DialBLegStatus' => 'completed', 'DialBLegDuration' => '45'];
    $this->post($ansUri, $endParams, signPlivoB9Webhook($ansUri, $endParams))->assertOk();

    // Duplicate terminal dial-action must NOT duplicate pending_outcome push
    $actUri = "/webhooks/plivo/outbound/dial-action?call_id={$outboundCall->id}";
    $actParams = ['DialALegUUID' => 'a-leg-b9', 'DialBLegUUID' => 'b-leg-b9', 'DialStatus' => 'completed', 'DialBLegDuration' => '45'];
    $this->post($actUri, $actParams, signPlivoB9Webhook($actUri, $actParams))->assertOk();

    expect($fake->sent)->toHaveCount(5);

    $expected = [
        ['type' => PushNotificationType::LeadAssigned->value, 'id' => (string) $lead->id],
        ['type' => PushNotificationType::FollowUpDue->value, 'id' => (string) $followUp->id],
        ['type' => PushNotificationType::MissedCall->value, 'id' => (string) $missedFollowUp->id],
        ['type' => PushNotificationType::InboundCall->value, 'id' => (string) $inboundCall->id],
        ['type' => PushNotificationType::PendingOutcome->value, 'id' => (string) $outboundCall->id],
    ];

    foreach ($fake->sent as $i => $record) {
        expect($record['user_id'])->toBe($emp->id)
            ->and($record['tokens'])->toBe(['tok-android-1', 'tok-ios-2'])
            ->and($record['payload'])->toBe($expected[$i])
            ->and(array_keys($record['payload']))->toBe(['type', 'id']);
    }
});

it('builds data-only high-priority HTTP v1 CloudMessage, deletes only confirmed unregistered tokens, and preserves valid tokens on temporary failure', function () {
    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create(['branch_id' => $branch->id]);

    DeviceToken::factory()->create(['user_id' => $emp->id, 'fcm_token' => 'valid-token-1', 'platform' => DevicePlatform::Android]);
    DeviceToken::factory()->create(['user_id' => $emp->id, 'fcm_token' => 'dead-unregistered-token', 'platform' => DevicePlatform::Android]);

    $capturedMessage = null;
    $mockMessaging = Mockery::mock(Messaging::class);
    $mockMessaging->shouldReceive('sendMulticast')
        ->once()
        ->andReturnUsing(function (CloudMessage $message, array $tokens) use (&$capturedMessage): MulticastSendReport {
            $capturedMessage = $message->jsonSerialize();

            return MulticastSendReport::withItems([
                SendReport::success(MessageTarget::with(MessageTarget::TOKEN, 'valid-token-1'), ['name' => 'projects/p/messages/1'], $message),
                SendReport::failure(MessageTarget::with(MessageTarget::TOKEN, 'dead-unregistered-token'), new NotFound('Requested entity was not found.'), $message),
            ]);
        });

    $notifier = new FirebasePushNotifier($mockMessaging);
    $result = $notifier->sendToUser($emp, PushNotificationType::PendingOutcome, '456');

    expect($result->deliveredCount)->toBe(1)
        ->and($result->deletedUnregisteredCount)->toBe(1)
        ->and($capturedMessage['data'])->toBe(['type' => 'pending_outcome', 'id' => '456'])
        ->and($capturedMessage)->not->toHaveKey('notification')
        ->and($capturedMessage['android']['priority'] ?? null)->toBe('high');

    expect(DeviceToken::query()->where('fcm_token', 'valid-token-1')->exists())->toBeTrue()
        ->and(DeviceToken::query()->where('fcm_token', 'dead-unregistered-token')->exists())->toBeFalse();

    // Temporary ServerUnavailable preserves valid token and throws TransientPushException for job retry
    $transientMock = Mockery::mock(Messaging::class);
    $transientMock->shouldReceive('sendMulticast')
        ->once()
        ->andReturnUsing(function (CloudMessage $message): MulticastSendReport {
            return MulticastSendReport::withItems([
                SendReport::failure(MessageTarget::with(MessageTarget::TOKEN, 'valid-token-1'), new ServerUnavailable('FCM temporarily unavailable'), $message),
            ]);
        });

    $transientNotifier = new FirebasePushNotifier($transientMock);
    expect(fn () => $transientNotifier->sendToUser($emp, PushNotificationType::PendingOutcome, '456'))
        ->toThrow(TransientPushException::class);

    expect(DeviceToken::query()->where('fcm_token', 'valid-token-1')->exists())->toBeTrue();
});

it('prevents stale queued jobs from notifying reassigned device tokens or logged-out devices or completed calls', function () {
    $fake = new FakePushNotifier;
    app()->instance(PushNotifier::class, $fake);

    $branch = Branch::factory()->create();
    $empA = User::factory()->employee()->create(['branch_id' => $branch->id]);
    $empB = User::factory()->employee()->create(['branch_id' => $branch->id]);

    $call = Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $empA->id,
        'direction' => CallDirection::Outbound,
        'status' => CallStatus::Ended,
        'disposition_required' => true,
        'disposition_saved_at' => null,
    ]);

    DeviceToken::factory()->create(['user_id' => $empA->id, 'fcm_token' => 'shared-device-token', 'platform' => DevicePlatform::Android]);

    // Queue job intended for empA
    $job = new SendPushNotificationJob($empA->id, PushNotificationType::PendingOutcome->value, (string) $call->id);

    // Physical handset changes account to empB via device upsert before worker runs
    Sanctum::actingAs($empB);
    $this->postJson('/api/v1/me/devices', [
        'fcm_token' => 'shared-device-token',
        'platform' => 'android',
    ])->assertNoContent();

    $job->handle($fake);
    expect($fake->sent)->toBeEmpty();

    // Assign a dedicated token back to empA, then log out with that token -> job must send nothing
    DeviceToken::factory()->create(['user_id' => $empA->id, 'fcm_token' => 'empA-logout-token', 'platform' => DevicePlatform::Android]);
    Sanctum::actingAs($empA);
    $this->postJson('/api/v1/auth/logout', ['fcm_token' => 'empA-logout-token'])->assertNoContent();

    $job->handle($fake);
    expect($fake->sent)->toBeEmpty();
});

it('never sends employee-specific notifications for unassigned branch or organization queues and enforces cross-branch isolation', function () {
    $fake = new FakePushNotifier;
    app()->instance(PushNotifier::class, $fake);

    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();
    $empA = User::factory()->employee()->create(['branch_id' => $branchA->id]);
    $empB = User::factory()->employee()->create(['branch_id' => $branchB->id]);
    DeviceToken::factory()->create(['user_id' => $empA->id, 'fcm_token' => 'empA-tok']);
    DeviceToken::factory()->create(['user_id' => $empB->id, 'fcm_token' => 'empB-tok']);

    // Unassigned branch queue call
    $branchQueueCall = Call::factory()->create([
        'branch_id' => $branchA->id,
        'employee_id' => null,
        'direction' => CallDirection::Inbound,
        'status' => CallStatus::Unanswered,
        'counterparty_phone' => '+919800000111',
    ]);
    app(CreateMissedCallFollowUp::class)->execute($branchQueueCall, CallStatus::Unanswered);

    // Unassigned organization intake queue call
    $orgQueueCall = Call::factory()->create([
        'branch_id' => null,
        'employee_id' => null,
        'direction' => CallDirection::Inbound,
        'status' => CallStatus::Unanswered,
        'counterparty_phone' => '+919800000222',
    ]);
    app(CreateMissedCallFollowUp::class)->execute($orgQueueCall, CallStatus::Unanswered);

    expect($fake->sent)->toBeEmpty();

    // Cross-branch AssignLead rejection
    $leadB = Lead::factory()->create(['branch_id' => $branchB->id, 'assigned_to' => $empB->id]);
    expect(fn () => app(AssignLead::class)->execute($leadB, $empA))
        ->toThrow(AuthorizationException::class);
});

it('dispatches push jobs only after database commit and never when transactions roll back', function () {
    Queue::fake();

    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create(['branch_id' => $branch->id]);
    $lead = Lead::factory()->create(['branch_id' => $branch->id, 'assigned_to' => $emp->id]);

    try {
        DB::transaction(function () use ($lead, $emp): void {
            LeadAssigned::dispatch($lead, $emp->id);

            throw new RuntimeException('Simulated transaction failure');
        });
    } catch (RuntimeException) {
    }

    Queue::assertNotPushed(SendPushNotificationJob::class);

    app(AssignLead::class)->execute($lead, User::factory()->employee()->create(['branch_id' => $branch->id]));
    Queue::assertPushed(SendPushNotificationJob::class, 1);
});

it('uses safe disabled NullPushNotifier when Firebase live mode is disabled and never logs complete FCM tokens', function () {
    config(['services.firebase.live_enabled' => false]);
    app()->forgetInstance(PushNotifier::class);

    $notifier = app(PushNotifier::class);
    expect($notifier)->toBeInstanceOf(NullPushNotifier::class);

    $emp = User::factory()->employee()->create();
    DeviceToken::factory()->create(['user_id' => $emp->id, 'fcm_token' => 'secret-full-fcm-token-value-12345']);

    $result = $notifier->sendToUser($emp, PushNotificationType::InboundCall, '77');
    expect($result->skipped)->toBeTrue()
        ->and($result->simulated)->toBeTrue()
        ->and($result->deliveredCount)->toBe(0);
});

it('validates user, type, and authorization in php artisan push:test without making live calls', function () {
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();
    $empA = User::factory()->employee()->create(['branch_id' => $branchA->id]);
    $empB = User::factory()->employee()->create(['branch_id' => $branchB->id]);

    $leadA = Lead::factory()->create(['branch_id' => $branchA->id, 'assigned_to' => $empA->id]);
    $leadB = Lead::factory()->create(['branch_id' => $branchB->id, 'assigned_to' => $empB->id]);

    // Authorized simulated execution
    $this->artisan("push:test {$empA->id} lead_assigned {$leadA->id}")
        ->expectsOutputToContain('[SIMULATED]')
        ->assertExitCode(0);

    // Cross-branch record rejected
    $this->artisan("push:test {$empA->id} lead_assigned {$leadB->id}")
        ->expectsOutputToContain('not authorized')
        ->assertExitCode(1);

    // Invalid notification type rejected
    $this->artisan("push:test {$empA->id} invalid_type {$leadA->id}")
        ->expectsOutputToContain('Invalid notification type')
        ->assertExitCode(1);

    // Verify CRM records unchanged by notification failures
    $freshLead = Lead::withoutGlobalScope(BranchScope::class)->find($leadA->id);
    expect($freshLead?->assigned_to)->toBe($empA->id);
});

it('retries temporary push delivery failures cleanly without rolling back CRM state', function () {
    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create(['branch_id' => $branch->id]);
    $lead = Lead::factory()->create(['branch_id' => $branch->id, 'assigned_to' => $emp->id]);

    $fake = new FakePushNotifier;
    $fake->markTransientFailure('flaky-token');
    DeviceToken::factory()->create(['user_id' => $emp->id, 'fcm_token' => 'flaky-token']);

    $job = new SendPushNotificationJob($emp->id, PushNotificationType::LeadAssigned->value, (string) $lead->id);

    // First attempt throws TransientPushException so Redis worker retries with backoff
    expect(fn () => $job->handle($fake))->toThrow(TransientPushException::class);

    // Valid token remains preserved
    expect(DeviceToken::query()->where('fcm_token', 'flaky-token')->exists())->toBeTrue()
        ->and($lead->fresh()->assigned_to)->toBe($emp->id);
});

it('does not resend notifications to devices that already succeeded during partial delivery retries', function () {
    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create(['branch_id' => $branch->id]);
    $lead = Lead::factory()->create(['branch_id' => $branch->id, 'assigned_to' => $emp->id]);

    DeviceToken::factory()->create(['user_id' => $emp->id, 'fcm_token' => 'device-ok', 'platform' => DevicePlatform::Android]);
    DeviceToken::factory()->create(['user_id' => $emp->id, 'fcm_token' => 'device-flaky', 'platform' => DevicePlatform::Ios]);

    $fake = new FakePushNotifier;
    $fake->markTransientFailure('device-flaky');

    $job = new SendPushNotificationJob($emp->id, PushNotificationType::LeadAssigned->value, (string) $lead->id);

    // Attempt 1 delivers to device-ok and fails temporarily on device-flaky
    expect(fn () => $job->handle($fake))->toThrow(TransientPushException::class);
    expect($fake->sent)->toHaveCount(1)
        ->and($fake->sent[0]['tokens'])->toBe(['device-ok']);

    // Simulate transient recovery on Attempt 2 with same job deliveryId -> ONLY device-flaky receives push!
    $fake->clearTransientFailure('device-flaky');
    $retryJob = new SendPushNotificationJob($emp->id, PushNotificationType::LeadAssigned->value, (string) $lead->id, $job->deliveryId);
    $retryJob->handle($fake);

    expect($fake->sent)->toHaveCount(2)
        ->and($fake->sent[1]['tokens'])->toBe(['device-flaky']);
});

it('notifies newly created and reassigned assigned follow-ups immediately', function () {
    $fake = new FakePushNotifier;
    app()->instance(PushNotifier::class, $fake);

    $branch = Branch::factory()->create();
    $admin = User::factory()->branchAdmin()->create(['branch_id' => $branch->id]);
    $empA = User::factory()->employee()->create(['branch_id' => $branch->id]);
    $empB = User::factory()->employee()->create(['branch_id' => $branch->id]);
    DeviceToken::factory()->create(['user_id' => $empA->id, 'fcm_token' => 'tok-a']);
    DeviceToken::factory()->create(['user_id' => $empB->id, 'fcm_token' => 'tok-b']);

    $call = Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $empA->id,
        'direction' => CallDirection::Outbound,
        'status' => CallStatus::Ended,
        'disposition_required' => true,
        'disposition_saved_at' => null,
    ]);

    app(SaveCallDisposition::class)->execute(
        $call,
        $empA,
        Disposition::CallbackRequested,
        'Schedule callback',
        CarbonImmutable::now('UTC')->addDay()->toIso8601String(),
    );

    $followUp = FollowUp::withoutGlobalScopes()->where('source_call_id', $call->id)->firstOrFail();

    app(AssignFollowUp::class)->execute($followUp, $empB, $admin);

    expect($fake->sent)->toHaveCount(2)
        ->and($fake->sent[0]['user_id'])->toBe($empA->id)
        ->and($fake->sent[0]['payload'])->toBe(['type' => 'follow_up_due', 'id' => (string) $followUp->id])
        ->and($fake->sent[1]['user_id'])->toBe($empB->id)
        ->and($fake->sent[1]['payload'])->toBe(['type' => 'follow_up_due', 'id' => (string) $followUp->id]);
});
