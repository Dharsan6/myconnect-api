<?php

use App\Contracts\PushNotifier;
use App\Enums\CallDirection;
use App\Enums\CallStatus;
use App\Enums\Disposition;
use App\Enums\FollowUpQueue;
use App\Enums\FollowUpStatus;
use App\Models\Branch;
use App\Models\Call;
use App\Models\DeviceToken;
use App\Models\FollowUp;
use App\Models\User;
use App\Services\Push\FakePushNotifier;
use App\Services\Push\SendScheduledPushReminders;
use App\Services\SaveCallDisposition;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

it('notifies follow-ups due within the next five minutes strictly once per task and ignores queue/completed/out-of-window tasks', function () {
    $fake = new FakePushNotifier;
    app()->instance(PushNotifier::class, $fake);

    $now = CarbonImmutable::parse('2026-12-10T10:00:00Z');
    CarbonImmutable::setTestNow($now);

    $branch = Branch::factory()->create(['timezone' => 'Asia/Kolkata']);
    $emp = User::factory()->employee()->create(['branch_id' => $branch->id]);
    DeviceToken::factory()->create(['user_id' => $emp->id, 'fcm_token' => 'emp-sched-token']);

    // Due in 4 minutes -> SHOULD notify once
    $dueSoon = FollowUp::factory()->create([
        'branch_id' => $branch->id,
        'assigned_to' => $emp->id,
        'queue' => null,
        'status' => FollowUpStatus::Scheduled,
        'due_at' => $now->addMinutes(4),
    ]);

    // Due in 10 minutes -> too early (stays outside 5-min window even +1m later)
    FollowUp::factory()->create([
        'branch_id' => $branch->id,
        'assigned_to' => $emp->id,
        'queue' => null,
        'status' => FollowUpStatus::Scheduled,
        'due_at' => $now->addMinutes(10),
    ]);

    // Overdue by 10 minutes -> excluded from upcoming-due reminder window
    FollowUp::factory()->create([
        'branch_id' => $branch->id,
        'assigned_to' => $emp->id,
        'queue' => null,
        'status' => FollowUpStatus::Scheduled,
        'due_at' => $now->subMinutes(10),
    ]);

    // Completed -> excluded
    FollowUp::factory()->create([
        'branch_id' => $branch->id,
        'assigned_to' => $emp->id,
        'queue' => null,
        'status' => FollowUpStatus::Completed,
        'due_at' => $now->addMinutes(2),
    ]);

    // Branch queue (unassigned) -> excluded
    FollowUp::factory()->create([
        'branch_id' => $branch->id,
        'assigned_to' => null,
        'queue' => FollowUpQueue::Branch,
        'status' => FollowUpStatus::Scheduled,
        'due_at' => $now->addMinutes(2),
    ]);

    $firstRun = app(SendScheduledPushReminders::class)->execute($now);
    expect($firstRun['follow_up_reminders'])->toBe(1)
        ->and($fake->sent)->toHaveCount(1)
        ->and($fake->sent[0]['payload'])->toBe(['type' => 'follow_up_due', 'id' => (string) $dueSoon->id]);

    // Immediate rerun & rerun 1 minute later must not duplicate reminder
    $secondRun = app(SendScheduledPushReminders::class)->execute($now->addMinute());
    expect($secondRun['follow_up_reminders'])->toBe(0)
        ->and($fake->sent)->toHaveCount(1);
});

it('sends hourly pending-outcome reminders older than 15 minutes up to max 3 and stops when disposition is saved', function () {
    $fake = new FakePushNotifier;
    app()->instance(PushNotifier::class, $fake);

    $baseTime = CarbonImmutable::parse('2026-12-10T08:00:00Z');
    CarbonImmutable::setTestNow($baseTime);

    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create(['branch_id' => $branch->id]);
    DeviceToken::factory()->create(['user_id' => $emp->id, 'fcm_token' => 'emp-pending-token']);

    $callA = Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $emp->id,
        'direction' => CallDirection::Outbound,
        'status' => CallStatus::Ended,
        'ended_at' => $baseTime,
        'disposition_required' => true,
        'disposition_saved_at' => null,
    ]);

    $callB = Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $emp->id,
        'direction' => CallDirection::Outbound,
        'status' => CallStatus::Ended,
        'ended_at' => $baseTime,
        'disposition_required' => true,
        'disposition_saved_at' => null,
    ]);

    $scheduler = app(SendScheduledPushReminders::class);

    // At +10 min: not eligible yet (<= 15m)
    CarbonImmutable::setTestNow($baseTime->addMinutes(10));
    expect($scheduler->execute($baseTime->addMinutes(10))['pending_outcome_reminders'])->toBe(0);

    // At +16 min: Reminder #1 fires for both calls
    $t1 = $baseTime->addMinutes(16);
    CarbonImmutable::setTestNow($t1);
    expect($scheduler->execute($t1)['pending_outcome_reminders'])->toBe(2);
    expect(collect($fake->sent)->where('id', (string) $callA->id)->count())->toBe(1);

    // Save disposition on callB after reminder #1 -> callB must receive zero further reminders
    app(SaveCallDisposition::class)->execute($callB, $emp, Disposition::NotInterested, 'Cleared');

    // At +45 min (29m since reminder #1): too soon (< 60m)
    $tooSoon = $t1->addMinutes(29);
    CarbonImmutable::setTestNow($tooSoon);
    expect($scheduler->execute($tooSoon)['pending_outcome_reminders'])->toBe(0);

    // At +1h since t1: Reminder #2 fires only for callA
    $t2 = $t1->addHour();
    CarbonImmutable::setTestNow($t2);
    expect($scheduler->execute($t2)['pending_outcome_reminders'])->toBe(1);

    // At +1h since t2: Reminder #3 fires only for callA
    $t3 = $t2->addHour();
    CarbonImmutable::setTestNow($t3);
    expect($scheduler->execute($t3)['pending_outcome_reminders'])->toBe(1);

    // At +1h since t3: Max 3 reached -> ZERO further reminders!
    $t4 = $t3->addHour();
    CarbonImmutable::setTestNow($t4);
    expect($scheduler->execute($t4)['pending_outcome_reminders'])->toBe(0);

    expect($callA->fresh()->pending_reminder_count)->toBe(3)
        ->and($callB->fresh()->pending_reminder_count)->toBe(1)
        ->and(collect($fake->sent)->where('id', (string) $callA->id)->count())->toBe(3)
        ->and(collect($fake->sent)->where('id', (string) $callB->id)->count())->toBe(1);

    // Command executes cleanly
    $this->artisan('notifications:send-reminders')->assertExitCode(0);
});

it('restores reminder tracking fields when queue dispatch fails after commit so reminders are never permanently lost', function () {
    $now = CarbonImmutable::parse('2026-12-10T10:00:00Z');
    CarbonImmutable::setTestNow($now);

    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create(['branch_id' => $branch->id]);

    $followUp = FollowUp::factory()->create([
        'branch_id' => $branch->id,
        'assigned_to' => $emp->id,
        'queue' => null,
        'status' => FollowUpStatus::Scheduled,
        'due_at' => $now->addMinutes(2),
    ]);

    $call = Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $emp->id,
        'direction' => CallDirection::Outbound,
        'status' => CallStatus::Ended,
        'ended_at' => $now->subMinutes(20),
        'disposition_required' => true,
        'disposition_saved_at' => null,
    ]);

    // Simulate queue/dispatch failure on afterCommit
    Illuminate\Support\Facades\Event::listen(App\Events\FollowUpDue::class, function (): void {
        throw new RuntimeException('Redis unavailable during dispatch');
    });

    app(SendScheduledPushReminders::class)->execute($now);

    expect($followUp->fresh()->due_reminder_sent_at)->toBeNull()
        ->and($call->fresh()->pending_reminder_count)->toBe(1); // call push uses Queue facade cleanly
});

it('recovers stale 2-phase reminder claims abandoned by a crashed scheduler worker after 120 seconds', function () {
    $fake = new FakePushNotifier;
    app()->instance(PushNotifier::class, $fake);

    $now = CarbonImmutable::parse('2026-12-10T10:05:00Z');
    CarbonImmutable::setTestNow($now);

    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create(['branch_id' => $branch->id]);
    DeviceToken::factory()->create(['user_id' => $emp->id, 'fcm_token' => 'emp-crash-recover-tok']);

    // Simulate a SIGKILL crash 3 minutes ago after DB claim committed before queue dispatch
    $staleFollowUp = FollowUp::factory()->create([
        'branch_id' => $branch->id,
        'assigned_to' => $emp->id,
        'queue' => null,
        'status' => FollowUpStatus::Scheduled,
        'due_at' => $now->addMinutes(2),
        'due_reminder_sent_at' => null,
        'due_reminder_claimed_at' => $now->subMinutes(3),
    ]);

    $staleCall = Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $emp->id,
        'direction' => CallDirection::Outbound,
        'status' => CallStatus::Ended,
        'ended_at' => $now->subMinutes(20),
        'disposition_required' => true,
        'disposition_saved_at' => null,
        'pending_reminder_count' => 0,
        'pending_reminder_claimed_at' => $now->subMinutes(3),
    ]);

    // Also create a fresh in-flight claim (< 120s old) which must NOT be double-claimed!
    FollowUp::factory()->create([
        'branch_id' => $branch->id,
        'assigned_to' => $emp->id,
        'queue' => null,
        'status' => FollowUpStatus::Scheduled,
        'due_at' => $now->addMinutes(3),
        'due_reminder_sent_at' => null,
        'due_reminder_claimed_at' => $now->subSeconds(30),
    ]);

    $result = app(SendScheduledPushReminders::class)->execute($now);

    expect($result['follow_up_reminders'])->toBe(1)
        ->and($result['pending_outcome_reminders'])->toBe(1)
        ->and($staleFollowUp->fresh()->due_reminder_sent_at)->not->toBeNull()
        ->and($staleFollowUp->fresh()->due_reminder_claimed_at)->toBeNull()
        ->and($staleCall->fresh()->pending_reminder_count)->toBe(1)
        ->and($staleCall->fresh()->pending_reminder_claimed_at)->toBeNull();
});
