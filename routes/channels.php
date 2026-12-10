<?php

use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('employee.{id}', function (User $user, string|int $id): bool {
    return $user->is_active && (string) $user->id === (string) $id;
});
