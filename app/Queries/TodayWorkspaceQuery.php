<?php

namespace App\Queries;

use App\Enums\FollowUpStatus;
use App\Enums\Role;
use App\Models\Call;
use App\Models\FollowUp;
use App\Models\Lead;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

class TodayWorkspaceQuery
{
    /**
     * Build the authenticated employee's Today workspace payload.
     *
     * @return array{
     *     pending_outcome: Call|null,
     *     assigned_leads: Collection<int, Lead>,
     *     callbacks_due_today: Collection<int, FollowUp>,
     *     overdue_follow_ups: Collection<int, FollowUp>
     * }
     */
    public function execute(User $user, int $leadLimit = 20, int $followUpLimit = 50): array
    {
        if ($user->role !== Role::SuperAdmin && $user->branch_id === null) {
            return [
                'pending_outcome' => null,
                'assigned_leads' => collect(),
                'callbacks_due_today' => collect(),
                'overdue_follow_ups' => collect(),
            ];
        }

        $user->loadMissing('branch:id,timezone');
        $timezone = $user->branch?->timezone ?? config('myconnect.business_timezone', 'Asia/Kolkata');

        $nowUtc = CarbonImmutable::now('UTC');
        $todayEndUtc = $nowUtc->setTimezone($timezone)->endOfDay()->utc();

        $pendingOutcome = Call::query()
            ->with(['customer:id,branch_id,name,phone'])
            ->where('employee_id', $user->id)
            ->pendingOutcome()
            ->latest('id')
            ->first();

        $assignedLeads = Lead::query()
            ->with(['customer:id,branch_id,name,phone'])
            ->where('assigned_to', $user->id)
            ->orderByRaw('CASE WHEN leads.next_action_at IS NULL THEN 1 ELSE 0 END ASC')
            ->orderBy('leads.next_action_at', 'asc')
            ->orderBy('leads.id', 'asc')
            ->limit($leadLimit)
            ->get();

        $callbacksDueToday = FollowUp::query()
            ->with(['customer:id,branch_id,name,phone'])
            ->where('assigned_to', $user->id)
            ->where('status', '!=', FollowUpStatus::Completed->value)
            ->where('due_at', '>=', $nowUtc->format('Y-m-d H:i:s'))
            ->where('due_at', '<=', $todayEndUtc->format('Y-m-d H:i:s'))
            ->orderBy('due_at', 'asc')
            ->orderBy('id', 'asc')
            ->limit($followUpLimit)
            ->get();

        $overdueFollowUps = FollowUp::query()
            ->with(['customer:id,branch_id,name,phone'])
            ->where('assigned_to', $user->id)
            ->where('status', '!=', FollowUpStatus::Completed->value)
            ->where('due_at', '<', $nowUtc->format('Y-m-d H:i:s'))
            ->orderBy('due_at', 'asc')
            ->orderBy('id', 'asc')
            ->limit($followUpLimit)
            ->get();

        return [
            'pending_outcome' => $pendingOutcome,
            'assigned_leads' => $assignedLeads,
            'callbacks_due_today' => $callbacksDueToday,
            'overdue_follow_ups' => $overdueFollowUps,
        ];
    }
}
