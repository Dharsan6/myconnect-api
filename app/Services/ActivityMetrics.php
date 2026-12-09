<?php

namespace App\Services;

use App\Enums\CallDirection;
use App\Enums\Disposition;
use App\Enums\FollowUpStatus;
use App\Enums\Role;
use App\Models\Call;
use App\Models\FollowUp;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Centralized activity metric definitions shared by mobile /me/activity and web reports.
 *
 * All reporting windows are evaluated in the branch's configured business timezone
 * (falling back to config('myconnect.business_timezone'), default Asia/Kolkata) and
 * converted to UTC for database timestamp queries.
 */
class ActivityMetrics
{
    public const RANGE_TODAY = 'today';

    public const RANGE_WEEK = 'week';

    public const RANGE_MONTH = 'month';

    /**
     * Resolve UTC reporting window [startUtc, endUtc] for a given range and employee.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public function rangeBounds(User $employee, string $range): array
    {
        $employee->loadMissing('branch:id,timezone');
        $timezone = $employee->branch?->timezone ?? config('myconnect.business_timezone', 'Asia/Kolkata');

        $nowLocal = CarbonImmutable::now('UTC')->setTimezone($timezone);

        return match ($range) {
            self::RANGE_TODAY => [
                $nowLocal->startOfDay()->utc(),
                $nowLocal->endOfDay()->utc(),
            ],
            self::RANGE_WEEK => [
                $nowLocal->startOfWeek(CarbonInterface::MONDAY)->utc(),
                $nowLocal->endOfWeek(CarbonInterface::SUNDAY)->utc(),
            ],
            self::RANGE_MONTH => [
                $nowLocal->startOfMonth()->utc(),
                $nowLocal->endOfMonth()->utc(),
            ],
            default => throw new \InvalidArgumentException("Unsupported activity range [{$range}]."),
        };
    }

    /**
     * Compute activity counts and recent calls for a single employee.
     *
     * Metric definitions:
     * - outbound_calls: Outbound calls (`direction = outbound`) belonging to the employee whose
     *   effective start timestamp (`COALESCE(started_at, created_at)`) falls within the window.
     * - answered_calls: Calls belonging to the employee where the customer leg answered
     *   (`answered_at IS NOT NULL` and `answered_at` falls within the window). Employee-leg-only
     *   answers leave `answered_at` null and are excluded.
     * - completed_follow_ups: Follow-ups assigned to the employee with `status = completed` whose
     *   `completed_at` timestamp falls within the window.
     * - conversions: Calls belonging to the employee with business `disposition = converted` whose
     *   `disposition_saved_at` timestamp falls within the window.
     *
     * @return array{
     *     range: string,
     *     counts: array{
     *         outbound_calls: int,
     *         answered_calls: int,
     *         completed_follow_ups: int,
     *         conversions: int
     *     },
     *     recent_calls: Collection<int, Call>
     * }
     */
    public function forEmployee(User $employee, string $range = self::RANGE_WEEK, int $recentLimit = 10): array
    {
        if ($employee->role !== Role::SuperAdmin && $employee->branch_id === null) {
            return [
                'range' => $range,
                'counts' => [
                    'outbound_calls' => 0,
                    'answered_calls' => 0,
                    'completed_follow_ups' => 0,
                    'conversions' => 0,
                ],
                'recent_calls' => collect(),
            ];
        }

        [$startUtc, $endUtc] = $this->rangeBounds($employee, $range);
        $startStr = $startUtc->format('Y-m-d H:i:s');
        $endStr = $endUtc->format('Y-m-d H:i:s');

        $callBase = Call::query()->where('employee_id', $employee->id);
        if ($employee->role !== Role::SuperAdmin) {
            $callBase->where('branch_id', $employee->branch_id);
        }

        $callAggregates = (clone $callBase)
            ->selectRaw(
                'SUM(CASE WHEN direction = ? AND COALESCE(started_at, created_at) BETWEEN ? AND ? THEN 1 ELSE 0 END) AS outbound_calls, '.
                'SUM(CASE WHEN answered_at IS NOT NULL AND answered_at BETWEEN ? AND ? THEN 1 ELSE 0 END) AS answered_calls, '.
                'SUM(CASE WHEN disposition = ? AND disposition_saved_at IS NOT NULL AND disposition_saved_at BETWEEN ? AND ? THEN 1 ELSE 0 END) AS conversions',
                [
                    CallDirection::Outbound->value,
                    $startStr,
                    $endStr,
                    $startStr,
                    $endStr,
                    Disposition::Converted->value,
                    $startStr,
                    $endStr,
                ]
            )
            ->first();

        $followUpQuery = FollowUp::query()
            ->where('assigned_to', $employee->id)
            ->where('status', FollowUpStatus::Completed->value)
            ->whereNotNull('completed_at')
            ->whereBetween('completed_at', [$startStr, $endStr]);

        if ($employee->role !== Role::SuperAdmin) {
            $followUpQuery->where('branch_id', $employee->branch_id);
        }

        $completedFollowUps = $followUpQuery->count();

        $recentCalls = (clone $callBase)
            ->with(['customer:id,branch_id,name,phone'])
            ->where(function (Builder $q) use ($startStr, $endStr): void {
                $q->whereBetween('started_at', [$startStr, $endStr])
                    ->orWhere(function (Builder $fallback) use ($startStr, $endStr): void {
                        $fallback->whereNull('started_at')
                            ->whereBetween('created_at', [$startStr, $endStr]);
                    });
            })
            ->orderByRaw('COALESCE(started_at, created_at) DESC')
            ->orderByDesc('id')
            ->limit($recentLimit)
            ->get();

        return [
            'range' => $range,
            'counts' => [
                'outbound_calls' => (int) ($callAggregates->outbound_calls ?? 0),
                'answered_calls' => (int) ($callAggregates->answered_calls ?? 0),
                'completed_follow_ups' => $completedFollowUps,
                'conversions' => (int) ($callAggregates->conversions ?? 0),
            ],
            'recent_calls' => $recentCalls,
        ];
    }
}
