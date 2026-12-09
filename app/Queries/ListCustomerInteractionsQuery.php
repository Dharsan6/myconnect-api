<?php

namespace App\Queries;

use App\Enums\Role;
use App\Models\Customer;
use App\Models\Interaction;
use App\Models\User;
use App\Support\OpaqueCursor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class ListCustomerInteractionsQuery
{
    /**
     * @return array{items: Collection<int, Interaction>, next_cursor: string|null}
     */
    public function execute(
        User $user,
        Customer $customer,
        int $limit = 20,
        ?string $cursor = null,
    ): array {
        $query = $customer->interactions()
            ->with(['call:id,status,disposition', 'employee:id,name']);

        if ($user->role === Role::TeamLeader) {
            $query->where(function (Builder $q) use ($user): void {
                $q->where('interactions.employee_id', $user->id);

                if ($user->team_id !== null) {
                    $q->orWhereIn(
                        'interactions.employee_id',
                        User::query()->select('id')->where('team_id', $user->team_id)
                    );
                }
            });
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
                $q->where('interactions.occurred_at', '<', $cursorTime)
                    ->orWhere(function (Builder $tie) use ($cursorTime, $cursorId): void {
                        $tie->where('interactions.occurred_at', '=', $cursorTime)
                            ->where('interactions.id', '<', $cursorId);
                    });
            });
        }

        $rows = $query
            ->orderByDesc('interactions.occurred_at')
            ->orderByDesc('interactions.id')
            ->limit($limit + 1)
            ->get();

        $hasMore = $rows->count() > $limit;
        $items = $hasMore ? $rows->slice(0, $limit)->values() : $rows->values();

        $nextCursor = null;
        if ($hasMore && $items->isNotEmpty()) {
            /** @var Interaction $last */
            $last = $items->last();
            $nextCursor = OpaqueCursor::encode([
                't' => $last->occurred_at->utc()->format('Y-m-d H:i:s'),
                'id' => $last->id,
            ]);
        }

        return [
            'items' => $items,
            'next_cursor' => $nextCursor,
        ];
    }
}
