<?php

namespace App\Services\Push;

use App\Contracts\PushNotifier;
use App\Enums\PushNotificationType;
use App\Exceptions\TransientPushException;
use App\Models\DeviceToken;
use App\Models\User;

/**
 * In-memory PushNotifier test double for automated Pest testing without external network calls.
 */
class FakePushNotifier implements PushNotifier
{
    /**
     * @var list<array{user_id: int, type: string, id: string, payload: array{type: string, id: string}, tokens: list<string>}>
     */
    public array $sent = [];

    /**
     * @var array<string, true>
     */
    private array $unregisteredTokens = [];

    /**
     * @var array<string, true>
     */
    private array $transientTokens = [];

    public function markUnregistered(string $token): void
    {
        $this->unregisteredTokens[$token] = true;
    }

    public function markTransientFailure(string $token): void
    {
        $this->transientTokens[$token] = true;
    }

    public function clearTransientFailure(string $token): void
    {
        unset($this->transientTokens[$token]);
    }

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
            if ($onlyTokens === []) {
                return new PushDeliveryResult(simulated: true, skipped: true);
            }
            $query->whereIn('fcm_token', $onlyTokens);
        }

        $tokens = $query
            ->pluck('fcm_token')
            ->filter(static fn ($token): bool => is_string($token) && $token !== '')
            ->values()
            ->all();

        if ($tokens === []) {
            return new PushDeliveryResult(simulated: true, skipped: true);
        }

        $delivered = [];
        $unregistered = [];
        $transientCount = 0;

        foreach ($tokens as $token) {
            if (isset($this->unregisteredTokens[$token])) {
                $unregistered[] = $token;

                continue;
            }
            if (isset($this->transientTokens[$token])) {
                $transientCount++;

                continue;
            }
            $delivered[] = $token;
        }

        $deletedCount = 0;
        if ($unregistered !== []) {
            $deletedCount = DeviceToken::query()
                ->where('user_id', $user->id)
                ->whereIn('fcm_token', $unregistered)
                ->delete();
        }

        if ($delivered !== []) {
            $payload = [
                'type' => $notificationType->value,
                'id' => (string) $id,
            ];

            $this->sent[] = [
                'user_id' => $user->id,
                'type' => $notificationType->value,
                'id' => (string) $id,
                'payload' => $payload,
                'tokens' => $delivered,
            ];
        }

        if ($transientCount > 0) {
            throw new TransientPushException(
                message: "Simulated transient FCM failure for user {$user->id}.",
                succeededTokens: $delivered,
            );
        }

        return new PushDeliveryResult(
            deliveredCount: count($delivered),
            deletedUnregisteredCount: $deletedCount,
            transientFailureCount: 0,
            simulated: true,
            skipped: false,
            succeededTokens: $delivered,
        );
    }
}
