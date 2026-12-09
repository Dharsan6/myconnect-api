<?php

use App\Enums\CallDirection;
use App\Enums\CallStatus;
use App\Enums\Disposition;
use App\Enums\FollowUpStatus;
use App\Models\Branch;
use App\Models\Call;
use App\Models\FollowUp;
use App\Models\User;
use App\Services\ActivityMetrics;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

afterEach(function () {
    CarbonImmutable::setTestNow();
});

it('computes today, week, and month boundaries in the branch business timezone', function () {
    // 2026-12-09 01:00:00 IST == 2026-12-08 19:30:00 UTC (previous UTC day!)
    $nowUtc = CarbonImmutable::create(2026, 12, 8, 19, 30, 0, 'UTC');
    CarbonImmutable::setTestNow($nowUtc);

    $branch = Branch::factory()->create(['timezone' => 'Asia/Kolkata']);
    $employee = User::factory()->employee()->create(['branch_id' => $branch->id]);
    $otherEmployee = User::factory()->employee()->create(['branch_id' => $branch->id]);

    // Outbound call at 2026-12-09 00:15 IST (2026-12-08 18:45 UTC) -> IS today in IST!
    Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $employee->id,
        'direction' => CallDirection::Outbound,
        'status' => CallStatus::Ended,
        'started_at' => CarbonImmutable::create(2026, 12, 8, 18, 45, 0, 'UTC'),
        'answered_at' => CarbonImmutable::create(2026, 12, 8, 18, 46, 0, 'UTC'),
        'disposition' => Disposition::Converted,
        'disposition_saved_at' => CarbonImmutable::create(2026, 12, 8, 18, 48, 0, 'UTC'),
    ]);

    // Employee-leg-only answer (answered_at is null) -> counts as outbound, NOT answered
    Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $employee->id,
        'direction' => CallDirection::Outbound,
        'status' => CallStatus::Unanswered,
        'employee_leg_uuid' => 'emp-only-leg',
        'customer_leg_uuid' => null,
        'started_at' => $nowUtc->subMinutes(10),
        'answered_at' => null,
    ]);

    // Inbound answered call -> counts in answered_calls, NOT outbound_calls
    Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $employee->id,
        'direction' => CallDirection::Inbound,
        'status' => CallStatus::Ended,
        'client_request_id' => null,
        'started_at' => $nowUtc->subMinutes(5),
        'answered_at' => $nowUtc->subMinutes(4),
    ]);

    // Call yesterday in IST (2026-12-08 23:00 IST == 2026-12-08 17:30 UTC) -> in week/month, NOT today
    Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $employee->id,
        'direction' => CallDirection::Outbound,
        'status' => CallStatus::Ended,
        'started_at' => CarbonImmutable::create(2026, 12, 8, 17, 30, 0, 'UTC'),
        'answered_at' => CarbonImmutable::create(2026, 12, 8, 17, 31, 0, 'UTC'),
    ]);

    // Call earlier in month (Dec 2, 2026) -> in month, NOT today or week (Dec 7 was Monday)
    Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $employee->id,
        'direction' => CallDirection::Outbound,
        'status' => CallStatus::Ended,
        'started_at' => CarbonImmutable::create(2026, 12, 2, 10, 0, 0, 'UTC'),
        'answered_at' => null,
    ]);

    // Completed follow-up today vs scheduled today (not completed) vs created earlier & completed today
    FollowUp::factory()->create([
        'branch_id' => $branch->id,
        'assigned_to' => $employee->id,
        'status' => FollowUpStatus::Completed,
        'due_at' => $nowUtc->subDays(2),
        'completed_at' => $nowUtc->subMinutes(15),
    ]);

    FollowUp::factory()->create([
        'branch_id' => $branch->id,
        'assigned_to' => $employee->id,
        'status' => FollowUpStatus::Scheduled,
        'due_at' => $nowUtc->addHours(2),
        'completed_at' => null,
    ]);

    // Other employee data must be excluded
    Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $otherEmployee->id,
        'direction' => CallDirection::Outbound,
        'status' => CallStatus::Ended,
        'started_at' => $nowUtc->subMinutes(2),
        'answered_at' => $nowUtc->subMinute(),
        'disposition' => Disposition::Converted,
        'disposition_saved_at' => $nowUtc,
    ]);

    $metrics = app(ActivityMetrics::class);

    $today = $metrics->forEmployee($employee, ActivityMetrics::RANGE_TODAY);
    expect($today['counts'])->toBe([
        'outbound_calls' => 2,
        'answered_calls' => 2,
        'completed_follow_ups' => 1,
        'conversions' => 1,
    ]);

    $week = $metrics->forEmployee($employee, ActivityMetrics::RANGE_WEEK);
    expect($week['counts'])->toBe([
        'outbound_calls' => 3,
        'answered_calls' => 3,
        'completed_follow_ups' => 1,
        'conversions' => 1,
    ]);

    $month = $metrics->forEmployee($employee, ActivityMetrics::RANGE_MONTH);
    expect($month['counts'])->toBe([
        'outbound_calls' => 4,
        'answered_calls' => 3,
        'completed_follow_ups' => 1,
        'conversions' => 1,
    ]);
});

it('returns zero counts on an empty dataset and rejects unsupported ranges', function () {
    $branch = Branch::factory()->create();
    $employee = User::factory()->employee()->create(['branch_id' => $branch->id]);

    $metrics = app(ActivityMetrics::class);
    $result = $metrics->forEmployee($employee, ActivityMetrics::RANGE_WEEK);

    expect($result['counts'])->toBe([
        'outbound_calls' => 0,
        'answered_calls' => 0,
        'completed_follow_ups' => 0,
        'conversions' => 0,
    ])->and($result['recent_calls'])->toHaveCount(0);

    expect(fn () => $metrics->forEmployee($employee, 'year'))
        ->toThrow(InvalidArgumentException::class);
});
