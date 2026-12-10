<?php

namespace App\Services\Push;

use App\Contracts\PushNotifier;
use App\Enums\PushNotificationType;
use App\Models\User;
use Illuminate\Support\Facades\Log;

/**
 * Safe disabled no-op PushNotifier used when live Firebase delivery is disabled.
 */
class NullPushNotifier implements PushNotifier
{
    /**
     * @param  list<string>|null  $onlyTokens
     */
    public function sendToUser(
        User $user,
        PushNotificationType|string $type,
        string|int $id,
        ?array $onlyTokens = null,
    ): PushDeliveryResult {
        $notificationType = $type instanceof PushNotificationType
            ? $type
            : PushNotificationType::from($type);

        $query = $user->deviceTokens()->where('user_id', $user->id);
        if ($onlyTokens !== null) {
            $query->whereIn('fcm_token', $onlyTokens);
        }
        $deviceCount = $query->count();

        Log::debug('Push notification skipped because FIREBASE_LIVE_ENABLED is false.', [
            'user_id' => $user->id,
            'type' => $notificationType->value,
            'id' => (string) $id,
            'device_count' => $deviceCount,
        ]);

        return new PushDeliveryResult(
            deliveredCount: 0,
            deletedUnregisteredCount: 0,
            transientFailureCount: 0,
            simulated: true,
            skipped: true,
        );
    }
}
