<?php

namespace App\Actions\Auth;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

class FindUserByIdentifier
{
    /**
     * Locate a user by case-insensitive email or employee code.
     */
    public function execute(string $identifier, bool $lockForUpdate = false): ?User
    {
        $normalized = trim($identifier);
        if ($normalized === '') {
            return null;
        }

        $lower = mb_strtolower($normalized);
        $upper = mb_strtoupper($normalized);

        $query = User::query()->where(function (Builder $builder) use ($lower, $upper): void {
            $builder->whereRaw('LOWER(email) = ?', [$lower])
                ->orWhereRaw('UPPER(employee_code) = ?', [$upper]);
        });

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        return $query->first();
    }
}
