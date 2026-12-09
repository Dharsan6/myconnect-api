<?php

namespace App\Models\Scopes;

use App\Enums\Role;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Support\Facades\Auth;

class BranchScope implements Scope
{
    private static bool $bypassForTrustedContext = false;

    /**
     * Execute trusted system-level work (e.g., background jobs or verified webhooks)
     * without branch filtering. Never invoke from user-facing HTTP controllers.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function withoutBranchScope(Closure $callback): mixed
    {
        $previous = self::$bypassForTrustedContext;
        self::$bypassForTrustedContext = true;

        try {
            return $callback();
        } finally {
            self::$bypassForTrustedContext = $previous;
        }
    }

    public function apply(Builder $builder, Model $model): void
    {
        if (self::$bypassForTrustedContext) {
            return;
        }

        if (Auth::hasUser()) {
            $user = Auth::user();

            if ($user->role === Role::SuperAdmin) {
                return;
            }

            if ($user->branch_id === null) {
                $builder->whereRaw('1 = 0');

                return;
            }

            $builder->where($model->qualifyColumn('branch_id'), $user->branch_id);

            return;
        }

        // Fail closed for unauthenticated HTTP requests. Only non-HTTP console
        // execution (seeders, Artisan commands, queued jobs, and test setup)
        // runs outside an authenticated user session.
        if (app()->runningInConsole() && ! self::isHandlingHttpRoute()) {
            return;
        }

        $builder->whereRaw('1 = 0');
    }

    private static function isHandlingHttpRoute(): bool
    {
        return app()->bound('request') && request()->route() !== null;
    }
}
