<?php

namespace App\Contracts;

use App\Enums\PushNotificationType;
use App\Models\User;
use App\Services\Push\PushDeliveryResult;

interface PushNotifier
{
    /**
     * @param  list<string>|null  $onlyTokens
     */
    public function sendToUser(
        User $user,
        PushNotificationType|string $type,
        string|int $id,
        ?array $onlyTokens = null,
    ): PushDeliveryResult;
}
