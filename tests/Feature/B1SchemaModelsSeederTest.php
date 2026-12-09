<?php

use App\Enums\Availability;
use App\Enums\CallDirection;
use App\Enums\CallStatus;
use App\Enums\DevicePlatform;
use App\Enums\Disposition;
use App\Enums\FollowUpQueue;
use App\Enums\FollowUpReason;
use App\Enums\FollowUpStatus;
use App\Enums\InteractionType;
use App\Enums\LeadStatus;
use App\Enums\Role;
use App\Models\ActivationCode;
use App\Models\Branch;
use App\Models\Call;
use App\Models\Customer;
use App\Models\DeviceToken;
use App\Models\FollowUp;
use App\Models\Interaction;
use App\Models\Lead;
use App\Models\Recording;
use App\Models\Team;
use App\Models\User;
use App\Models\WebhookEvent;
use Database\Seeders\DemoSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

it('wires all Eloquent model relationships and casts accurately', function () {
    $branch = Branch::factory()->create();
    $team = Team::factory()->create(['branch_id' => $branch->id]);
    $employee = User::factory()->employee()->create([
        'branch_id' => $branch->id,
        'team_id' => $team->id,
        'availability' => Availability::Available,
    ]);
    $activationCode = ActivationCode::factory()->create(['user_id' => $employee->id]);
    $customer = Customer::factory()->create([
        'branch_id' => $branch->id,
        'tags' => ['enterprise', 'priority'],
    ]);
    $lead = Lead::factory()->create([
        'branch_id' => $branch->id,
        'customer_id' => $customer->id,
        'assigned_to' => $employee->id,
        'status' => LeadStatus::Interested,
    ]);

    $sourceCall = Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $employee->id,
        'lead_id' => $lead->id,
        'customer_id' => $customer->id,
        'direction' => CallDirection::Inbound,
        'status' => CallStatus::Unanswered,
        'client_request_id' => null,
        'employee_leg_uuid' => 'emp-leg-1',
        'customer_leg_uuid' => 'cust-leg-1',
    ]);

    $followUp = FollowUp::factory()->create([
        'branch_id' => $branch->id,
        'assigned_to' => $employee->id,
        'queue' => FollowUpQueue::Branch,
        'lead_id' => $lead->id,
        'customer_id' => $customer->id,
        'status' => FollowUpStatus::Scheduled,
        'reason' => FollowUpReason::MissedCall,
        'source_call_id' => $sourceCall->id,
    ]);

    $callbackCall = Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $employee->id,
        'lead_id' => $lead->id,
        'customer_id' => $customer->id,
        'follow_up_id' => $followUp->id,
        'direction' => CallDirection::Outbound,
        'status' => CallStatus::Ended,
        'disposition_required' => false,
        'disposition' => Disposition::Converted,
        'disposition_saved_at' => now(),
    ]);

    $interaction = Interaction::factory()->create([
        'branch_id' => $branch->id,
        'customer_id' => $customer->id,
        'type' => InteractionType::Call,
        'call_id' => $callbackCall->id,
        'follow_up_id' => $followUp->id,
        'employee_id' => $employee->id,
    ]);

    $recording = Recording::factory()->create([
        'branch_id' => $branch->id,
        'call_id' => $callbackCall->id,
        'storage_key' => 'recordings/secret-key.mp3',
    ]);

    $deviceToken = DeviceToken::factory()->create([
        'user_id' => $employee->id,
        'platform' => DevicePlatform::Android,
    ]);

    $webhookEvent = WebhookEvent::factory()->create([
        'payload' => ['CallUUID' => 'uuid-123', 'Event' => 'Hangup'],
        'processed_at' => now(),
    ]);

    // Enum, JSON, boolean and datetime casts
    expect($employee->role)->toBe(Role::Employee)
        ->and($employee->availability)->toBe(Availability::Available)
        ->and($customer->tags)->toBe(['enterprise', 'priority'])
        ->and($lead->status)->toBe(LeadStatus::Interested)
        ->and($callbackCall->direction)->toBe(CallDirection::Outbound)
        ->and($callbackCall->status)->toBe(CallStatus::Ended)
        ->and($callbackCall->disposition)->toBe(Disposition::Converted)
        ->and($callbackCall->disposition_required)->toBeFalse()
        ->and($callbackCall->disposition_saved_at)->toBeInstanceOf(Carbon\CarbonInterface::class)
        ->and($followUp->queue)->toBe(FollowUpQueue::Branch)
        ->and($followUp->status)->toBe(FollowUpStatus::Scheduled)
        ->and($followUp->reason)->toBe(FollowUpReason::MissedCall)
        ->and($interaction->type)->toBe(InteractionType::Call)
        ->and($deviceToken->platform)->toBe(DevicePlatform::Android)
        ->and($webhookEvent->payload)->toBe(['CallUUID' => 'uuid-123', 'Event' => 'Hangup'])
        ->and($webhookEvent->processed_at)->toBeInstanceOf(Carbon\CarbonInterface::class);

    // Relationships
    expect($branch->teams)->toHaveCount(1)
        ->and($branch->users)->toHaveCount(1)
        ->and($branch->customers)->toHaveCount(1)
        ->and($branch->leads)->toHaveCount(1)
        ->and($branch->calls)->toHaveCount(2)
        ->and($branch->followUps)->toHaveCount(1)
        ->and($branch->interactions)->toHaveCount(1)
        ->and($branch->recordings)->toHaveCount(1)
        ->and($team->branch->is($branch))->toBeTrue()
        ->and($team->users)->toHaveCount(1)
        ->and($employee->branch->is($branch))->toBeTrue()
        ->and($employee->team->is($team))->toBeTrue()
        ->and($employee->activationCodes->first()->is($activationCode))->toBeTrue()
        ->and($employee->assignedLeads->first()->is($lead))->toBeTrue()
        ->and($employee->calls)->toHaveCount(2)
        ->and($employee->assignedFollowUps->first()->is($followUp))->toBeTrue()
        ->and($employee->interactions->first()->is($interaction))->toBeTrue()
        ->and($employee->deviceTokens->first()->is($deviceToken))->toBeTrue()
        ->and($sourceCall->sourceFollowUp->is($followUp))->toBeTrue()
        ->and($followUp->sourceCall->is($sourceCall))->toBeTrue()
        ->and($callbackCall->followUp->is($followUp))->toBeTrue()
        ->and($followUp->calls->first()->is($callbackCall))->toBeTrue()
        ->and($recording->call->is($callbackCall))->toBeTrue();

    // Sensitive fields protected on serialization
    expect($employee->toArray())->not->toHaveKeys(['password', 'remember_token'])
        ->and($activationCode->toArray())->not->toHaveKey('code_hash')
        ->and($sourceCall->toArray())->not->toHaveKeys(['employee_leg_uuid', 'customer_leg_uuid'])
        ->and($recording->toArray())->not->toHaveKey('storage_key')
        ->and($deviceToken->toArray())->not->toHaveKey('fcm_token');
});

it('enforces unique employee extensions', function () {
    $branch = Branch::factory()->create();
    User::factory()->create(['branch_id' => $branch->id, 'extension' => '101']);

    expect(fn () => User::factory()->create([
        'branch_id' => $branch->id,
        'extension' => '101',
    ]))->toThrow(QueryException::class);
});

it('prevents duplicate call requests per employee while allowing other employees', function () {
    $branch = Branch::factory()->create();
    $emp1 = User::factory()->create(['branch_id' => $branch->id, 'extension' => '101']);
    $emp2 = User::factory()->create(['branch_id' => $branch->id, 'extension' => '102']);
    $uuid = (string) Str::uuid();

    Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $emp1->id,
        'client_request_id' => $uuid,
    ]);

    // Same employee + same client_request_id must fail
    expect(fn () => Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $emp1->id,
        'client_request_id' => $uuid,
    ]))->toThrow(QueryException::class);

    // Different employee + same client_request_id is allowed
    $otherCall = Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $emp2->id,
        'client_request_id' => $uuid,
    ]);

    expect($otherCall->exists)->toBeTrue();
});

it('prevents duplicate missed-call follow-ups for the same source call', function () {
    $branch = Branch::factory()->create();
    $employee = User::factory()->create(['branch_id' => $branch->id, 'extension' => '101']);
    $call = Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $employee->id,
        'direction' => CallDirection::Inbound,
        'status' => CallStatus::Unanswered,
        'client_request_id' => null,
    ]);

    FollowUp::factory()->create([
        'branch_id' => $branch->id,
        'assigned_to' => $employee->id,
        'reason' => FollowUpReason::MissedCall,
        'source_call_id' => $call->id,
    ]);

    expect(fn () => FollowUp::factory()->create([
        'branch_id' => $branch->id,
        'assigned_to' => $employee->id,
        'reason' => FollowUpReason::MissedCall,
        'source_call_id' => $call->id,
    ]))->toThrow(QueryException::class);
});

it('enforces unique constraints on webhook_events and device_tokens', function () {
    WebhookEvent::factory()->create(['unique_key' => 'plivo:call-1:hangup']);
    expect(fn () => WebhookEvent::factory()->create([
        'unique_key' => 'plivo:call-1:hangup',
    ]))->toThrow(QueryException::class);

    $user = User::factory()->create();
    DeviceToken::factory()->create([
        'user_id' => $user->id,
        'fcm_token' => 'token-abc-123',
    ]);

    expect(fn () => DeviceToken::factory()->create([
        'user_id' => $user->id,
        'fcm_token' => 'token-abc-123',
    ]))->toThrow(QueryException::class);
});

it('seeds expected demo accounts, extensions, hashed activation codes, customers, and leads', function () {
    $this->seed(DemoSeeder::class);

    expect(Branch::count())->toBe(2)
        ->and(Team::count())->toBe(2)
        ->and(User::where('role', Role::SuperAdmin)->count())->toBe(1)
        ->and(User::where('role', Role::BranchAdmin)->count())->toBe(2)
        ->and(User::where('role', Role::TeamLeader)->count())->toBe(2)
        ->and(User::where('role', Role::Employee)->count())->toBe(4)
        ->and(Customer::count())->toBe(40)
        ->and(Lead::count())->toBe(40)
        ->and(ActivationCode::count())->toBe(4);

    $employees = User::where('role', Role::Employee)->orderBy('extension')->get();
    expect($employees->pluck('extension')->all())->toBe(['101', '102', '201', '202']);

    foreach ($employees as $employee) {
        expect($employee->registered_phone)->toBe(config("myconnect.demo_phones.{$employee->extension}"))
            ->and($employee->availability)->toBe(Availability::Unavailable)
            ->and($employee->activationCodes)->toHaveCount(1);

        $activationCode = $employee->activationCodes->first();
        expect($activationCode->used_at)->toBeNull()
            ->and($activationCode->expires_at->isFuture())->toBeTrue()
            ->and(Hash::info($activationCode->code_hash)['algoName'])->not->toBe('unknown');
    }

    foreach (Branch::all() as $branch) {
        expect($branch->users()->where('role', Role::BranchAdmin)->count())->toBe(1)
            ->and($branch->users()->where('role', Role::TeamLeader)->count())->toBe(1)
            ->and($branch->users()->where('role', Role::Employee)->count())->toBe(2)
            ->and($branch->customers()->count())->toBe(20)
            ->and($branch->leads()->count())->toBe(20)
            ->and($branch->leads()->distinct('status')->count('status'))->toBe(count(LeadStatus::cases()));
    }
});
