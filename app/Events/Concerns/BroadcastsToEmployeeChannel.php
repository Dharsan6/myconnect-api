<?php

namespace App\Events\Concerns;

use App\Models\User;
use Illuminate\Broadcasting\PrivateChannel;

trait BroadcastsToEmployeeChannel
{
    public int $tries = 3;

    public int $timeout = 10;

    /**
     * @var list<int>
     */
    public array $backoff = [5, 30];

    public bool $afterCommit = true;

    protected function isBroadcastingEnabled(): bool
    {
        return ! in_array(config('broadcasting.default'), ['null', null, ''], true);
    }

    protected function isEmployeeActiveForBroadcast(?int $employeeId): bool
    {
        if ($employeeId === null || $employeeId <= 0) {
            return false;
        }

        return User::query()
            ->whereKey($employeeId)
            ->where('is_active', true)
            ->exists();
    }

    /**
     * @return array<int, PrivateChannel>
     */
    protected function employeePrivateChannels(?int $employeeId): array
    {
        return $employeeId !== null && $employeeId > 0
            ? [new PrivateChannel("employee.{$employeeId}")]
            : [];
    }

    /**
     * @return array{id: string}
     */
    protected function idOnlyPayload(int|string $id): array
    {
        return [
            'id' => (string) $id,
        ];
    }
}
