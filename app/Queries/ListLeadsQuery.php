<?php

namespace App\Queries;

use App\Enums\LeadStatus;
use App\Enums\Role;
use App\Models\Lead;
use App\Models\User;
use App\Support\OpaqueCursor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class ListLeadsQuery
{
    /**
     * @return array{items: Collection<int, Lead>, next_cursor: string|null}
     */
    public function execute(
        User $user,
        ?string $search = null,
        ?LeadStatus $status = null,
        int $limit = 20,
        ?string $cursor = null,
    ): array {
        if ($user->role !== Role::SuperAdmin && $user->branch_id === null) {
            return ['items' => collect(), 'next_cursor' => null];
        }

        $query = Lead::query()
            ->with(['customer:id,branch_id,name,phone']);

        $this->applyRoleScope($query, $user);

        if ($status !== null) {
            $query->where('leads.status', $status->value);
        }

        $trimmedSearch = trim((string) $search);
        if ($trimmedSearch !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $trimmedSearch);
            $query->whereHas('customer', function (Builder $customerQuery) use ($escaped): void {
                $customerQuery->where(function (Builder $inner) use ($escaped): void {
                    $inner->where('name', 'like', "%{$escaped}%")
                        ->orWhere('phone', 'like', "%{$escaped}%");
                });
            });
        }

        if ($cursor !== null && $cursor !== '') {
            $this->applyCursor($query, $cursor);
        }

        $rows = $query
            ->orderByRaw('CASE WHEN leads.next_action_at IS NULL THEN 1 ELSE 0 END ASC')
            ->orderBy('leads.next_action_at', 'asc')
            ->orderBy('leads.id', 'asc')
            ->limit($limit + 1)
            ->get();

        $hasMore = $rows->count() > $limit;
        $items = $hasMore ? $rows->slice(0, $limit)->values() : $rows->values();

        $nextCursor = null;
        if ($hasMore && $items->isNotEmpty()) {
            /** @var Lead $last */
            $last = $items->last();
            $nextCursor = OpaqueCursor::encode([
                'n' => $last->next_action_at === null,
                't' => $last->next_action_at?->utc()->format('Y-m-d H:i:s'),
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
                $q->where('leads.assigned_to', $user->id);

                if ($user->team_id !== null) {
                    $q->orWhereIn(
                        'leads.assigned_to',
                        User::query()->select('id')->where('team_id', $user->team_id)
                    );
                }
            });

            return;
        }

        $query->where('leads.assigned_to', $user->id);
    }

    private function applyCursor(Builder $query, string $cursor): void
    {
        $decoded = OpaqueCursor::decode($cursor, ['n', 't', 'id']);

        if (! is_bool($decoded['n']) || ! is_int($decoded['id'])) {
            throw ValidationException::withMessages([
                'cursor' => ['The cursor parameter is invalid.'],
            ]);
        }

        $cursorId = $decoded['id'];

        if ($decoded['n']) {
            $query->whereNull('leads.next_action_at')
                ->where('leads.id', '>', $cursorId);

            return;
        }

        if (! is_string($decoded['t'])) {
            throw ValidationException::withMessages([
                'cursor' => ['The cursor parameter is invalid.'],
            ]);
        }

        $cursorTime = $decoded['t'];

        $query->where(function (Builder $outer) use ($cursorTime, $cursorId): void {
            $outer->where(function (Builder $nonNull) use ($cursorTime, $cursorId): void {
                $nonNull->whereNotNull('leads.next_action_at')
                    ->where(function (Builder $cmp) use ($cursorTime, $cursorId): void {
                        $cmp->where('leads.next_action_at', '>', $cursorTime)
                            ->orWhere(function (Builder $tie) use ($cursorTime, $cursorId): void {
                                $tie->where('leads.next_action_at', '=', $cursorTime)
                                    ->where('leads.id', '>', $cursorId);
                            });
                    });
            })->orWhereNull('leads.next_action_at');
        });
    }
}
