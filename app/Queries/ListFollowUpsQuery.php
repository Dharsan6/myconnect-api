<?php

namespace App\Queries;

use App\Enums\FollowUpStatus;
use App\Enums\Role;
use App\Models\FollowUp;
use App\Models\User;
use App\Support\OpaqueCursor;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class ListFollowUpsQuery
{
    /**
     * @return array{items: Collection<int, FollowUp>, next_cursor: string|null}
     */
    public function execute(
        User $user,
        ?FollowUpStatus $status = null,
        int $limit = 20,
        ?string $cursor = null,
    ): array {
        if ($user->role !== Role::SuperAdmin && $user->branch_id === null) {
            return ['items' => collect(), 'next_cursor' => null];
        }

        $nowUtcStr = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s');

        $query = FollowUp::query()
            ->with(['customer:id,branch_id,name,phone']);

        $this->applyRoleScope($query, $user);

        if ($status !== null) {
            match ($status) {
                FollowUpStatus::Overdue => $query
                    ->where('follow_ups.status', '!=', FollowUpStatus::Completed->value)
                    ->where('follow_ups.due_at', '<', $nowUtcStr),
                FollowUpStatus::Completed => $query
                    ->where('follow_ups.status', FollowUpStatus::Completed->value),
                FollowUpStatus::Scheduled => $query
                    ->where('follow_ups.status', FollowUpStatus::Scheduled->value)
                    ->where('follow_ups.due_at', '>=', $nowUtcStr),
                FollowUpStatus::Rescheduled => $query
                    ->where('follow_ups.status', FollowUpStatus::Rescheduled->value)
                    ->where('follow_ups.due_at', '>=', $nowUtcStr),
            };
        }

        if ($cursor !== null && $cursor !== '') {
            $decoded = OpaqueCursor::decode($cursor, ['t', 'id']);
            if (! is_string($decoded['t']) || ! is_int($decoded['id'])) {
                throw ValidationException::withMessages([
                    'cursor' => ['The cursor parameter is invalid.'],
                ]);
            }

            $cursorTime = $decoded['t'];
            $cursorId = $decoded['id'];

            $query->where(function (Builder $q) use ($cursorTime, $cursorId): void {
                $q->where('follow_ups.due_at', '>', $cursorTime)
                    ->orWhere(function (Builder $tie) use ($cursorTime, $cursorId): void {
                        $tie->where('follow_ups.due_at', '=', $cursorTime)
                            ->where('follow_ups.id', '>', $cursorId);
                    });
            });
        }

        $rows = $query
            ->orderBy('follow_ups.due_at', 'asc')
            ->orderBy('follow_ups.id', 'asc')
            ->limit($limit + 1)
            ->get();

        $hasMore = $rows->count() > $limit;
        $items = $hasMore ? $rows->slice(0, $limit)->values() : $rows->values();

        $nextCursor = null;
        if ($hasMore && $items->isNotEmpty()) {
            /** @var FollowUp $last */
            $last = $items->last();
            $nextCursor = OpaqueCursor::encode([
                't' => $last->due_at->utc()->format('Y-m-d H:i:s'),
                'id' => $last->id,
            ]);
        }

        return [
            'items' => $items,
            'next_cursor' => $nextCursor,
        ];
    }

    private function applyRoleScope(Builder $query, User $user): void
    {
        if (in_array($user->role, [Role::SuperAdmin, Role::BranchAdmin], true)) {
            return;
        }

        if ($user->role === Role::TeamLeader) {
            $query->where(function (Builder $q) use ($user): void {
                $q->where('follow_ups.assigned_to', $user->id);

                if ($user->team_id !== null) {
                    $q->orWhereIn(
                        'follow_ups.assigned_to',
                        User::query()->select('id')->where('team_id', $user->team_id)
                    );
                }
            });

            return;
        }

        $query->where('follow_ups.assigned_to', $user->id);
    }
}
