<?php

namespace App\Queries;

use App\Enums\Role;
use App\Models\Call;
use App\Models\User;
use App\Support\OpaqueCursor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class ListCallsQuery
{
    /**
     * @return array{items: Collection<int, Call>, next_cursor: string|null}
     */
    public function execute(
        User $user,
        bool $pendingOnly = false,
        int $limit = 20,
        ?string $cursor = null,
    ): array {
        if ($user->role !== Role::SuperAdmin && $user->branch_id === null) {
            return ['items' => collect(), 'next_cursor' => null];
        }

        $query = Call::query()
            ->with(['customer:id,branch_id,name,phone']);

        $this->applyRoleScope($query, $user);

        if ($pendingOnly) {
            $query->pendingOutcome();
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
                $q->where('calls.created_at', '<', $cursorTime)
                    ->orWhere(function (Builder $tie) use ($cursorTime, $cursorId): void {
                        $tie->where('calls.created_at', '=', $cursorTime)
                            ->where('calls.id', '<', $cursorId);
                    });
            });
        }

        $rows = $query
            ->orderByDesc('calls.created_at')
            ->orderByDesc('calls.id')
            ->limit($limit + 1)
            ->get();

        $hasMore = $rows->count() > $limit;
        $items = $hasMore ? $rows->slice(0, $limit)->values() : $rows->values();

        $nextCursor = null;
        if ($hasMore && $items->isNotEmpty()) {
            /** @var Call $last */
            $last = $items->last();
            $nextCursor = OpaqueCursor::encode([
                't' => $last->created_at->utc()->format('Y-m-d H:i:s'),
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
                $q->where('calls.employee_id', $user->id);

                if ($user->team_id !== null) {
                    $q->orWhereIn(
                        'calls.employee_id',
                        User::query()->select('id')->where('team_id', $user->team_id)
                    );
                }
            });

            return;
        }

        $query->where('calls.employee_id', $user->id);
    }
}
