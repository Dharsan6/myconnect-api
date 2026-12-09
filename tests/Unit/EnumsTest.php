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

it('matches exact enum string values from CONVENTIONS section 3', function () {
    expect(array_column(CallStatus::cases(), 'value'))->toBe([
        'reserved', 'connecting', 'answered', 'busy', 'unanswered', 'failed', 'ended',
    ]);

    expect(array_column(CallDirection::cases(), 'value'))->toBe([
        'outbound', 'inbound',
    ]);

    expect(array_column(Disposition::cases(), 'value'))->toBe([
        'interested', 'not_interested', 'converted', 'wrong_number', 'callback_requested',
    ]);

    expect(array_column(FollowUpStatus::cases(), 'value'))->toBe([
        'scheduled', 'overdue', 'completed', 'rescheduled',
    ]);

    expect(array_column(Availability::cases(), 'value'))->toBe([
        'available', 'unavailable', 'on_a_call',
    ]);

    expect(array_column(LeadStatus::cases(), 'value'))->toBe([
        'new', 'contacted', 'interested', 'callback_pending', 'converted', 'not_interested', 'wrong_number',
    ]);

    expect(array_column(Role::cases(), 'value'))->toBe([
        'super_admin', 'branch_admin', 'team_leader', 'employee',
    ]);
});

it('matches schema and contract enum string values for follow-ups, interactions, and devices', function () {
    expect(array_column(FollowUpQueue::cases(), 'value'))->toBe(['branch', 'organization']);
    expect(array_column(FollowUpReason::cases(), 'value'))->toBe(['callback_requested', 'missed_call', 'scheduled', 'manual']);
    expect(array_column(InteractionType::cases(), 'value'))->toBe(['call', 'note', 'follow_up', 'status_change']);
    expect(array_column(DevicePlatform::cases(), 'value'))->toBe(['android', 'ios']);
});
