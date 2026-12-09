<?php

namespace App\Models\Concerns;

use App\Enums\Role;
use App\Models\Scopes\BranchScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

trait BelongsToBranch
{
    public static function bootBelongsToBranch(): void
    {
        static::addGlobalScope(new BranchScope());

        static::creating(function (Model $model): void {
            if ($model->getAttribute('branch_id') !== null) {
                return;
            }

            if (Auth::hasUser()) {
                $user = Auth::user();
                if ($user->role !== Role::SuperAdmin && $user->branch_id !== null) {
                    $model->setAttribute('branch_id', $user->branch_id);
                }
            }
        });
    }
}
