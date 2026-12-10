<?php

namespace App\Services\Push;

use App\Contracts\PushNotifier;
use App\Enums\PushNotificationType;
use App\Exceptions\TransientPushException;
use App\Models\DeviceToken;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Kreait\Firebase\Contract\Messaging;
use Kreait\Firebase\Exception\Messaging\ApiConnectionFailed;
use Kreait\Firebase\Exception\Messaging\NotFound;
use Kreait\Firebase\Exception\Messaging\QuotaExceeded;
use Kreait\Firebase\Exception\Messaging\SenderIdMismatch;
use Kreait\Firebase\Exception\Messaging\ServerError;
use Kreait\Firebase\Exception\Messaging\ServerUnavailable;
use Kreait\Firebase\Factory;
use Kreait\Firebase\Messaging\AndroidConfig;
use Kreait\Firebase\Messaging\CloudMessage;
use Kreait\Firebase\Messaging\SendReport;
use RuntimeException;

class FirebasePushNotifier implements PushNotifier
{
    public function __construct(
        private readonly ?Messaging $messaging = null,
    ) {}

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
                return new PushDeliveryResult(skipped: true);
            }
            $query->whereIn('fcm_token', $onlyTokens);
        }

        $tokens = $query
            ->pluck('fcm_token')
            ->filter(static fn ($token): bool => is_string($token) && trim($token) !== '')
            ->values()
            ->all();

        if ($tokens === []) {
            return new PushDeliveryResult(skipped: true);
        }

        $messaging = $this->resolveMessaging();
        $message = $this->buildDataOnlyMessage($notificationType, (string) $id);
        $report = $messaging->sendMulticast($message, $tokens);

        $tokensToDelete = [];
        $transientCount = 0;

        /** @var SendReport $failure */
        foreach ($report->failures()->getItems() as $failure) {
            $token = $failure->target()->value();
            $error = $failure->error();

            if (
                $failure->messageWasSentToUnknownToken()
                || $failure->messageTargetWasInvalid()
                || $error instanceof NotFound
                || $error instanceof SenderIdMismatch
            ) {
                $tokensToDelete[] = $token;

                continue;
            }

            if (
                $error instanceof ServerUnavailable
                || $error instanceof ServerError
                || $error instanceof QuotaExceeded
                || $error instanceof ApiConnectionFailed
            ) {
                $transientCount++;

                continue;
            }

            Log::warning('FCM permanent non-token failure encountered.', [
                'user_id' => $user->id,
                'type' => $notificationType->value,
                'token_sha256_prefix' => substr(hash('sha256', $token), 0, 12),
                'error_class' => $error !== null ? $error::class : 'unknown',
            ]);
        }

        $deletedCount = 0;
        if ($tokensToDelete !== []) {
            $deletedCount = DeviceToken::query()
                ->where('user_id', $user->id)
                ->whereIn('fcm_token', array_values(array_unique($tokensToDelete)))
                ->delete();
        }

        $succeededTokens = array_values($report->validTokens());
        $deliveredCount = count($succeededTokens);

        if ($transientCount > 0) {
            throw new TransientPushException(
                message: "Temporary FCM delivery failure for {$transientCount} device(s) belonging to user {$user->id}.",
                succeededTokens: $succeededTokens,
            );
        }

        return new PushDeliveryResult(
            deliveredCount: $deliveredCount,
            deletedUnregisteredCount: $deletedCount,
            transientFailureCount: 0,
            simulated: false,
            skipped: false,
            succeededTokens: $succeededTokens,
        );
    }

    public function buildDataOnlyMessage(PushNotificationType $type, string $id): CloudMessage
    {
        return CloudMessage::new()
            ->withData([
                'type' => $type->value,
                'id' => $id,
            ])
            ->withAndroidConfig(AndroidConfig::fromArray([
                'priority' => 'high',
            ]));
    }

    private function resolveMessaging(): Messaging
    {
        if ($this->messaging !== null) {
            return $this->messaging;
        }

        $credentialsPath = trim((string) config('services.firebase.credentials', ''));
        if ($credentialsPath === '' || ! is_file($credentialsPath) || ! is_readable($credentialsPath)) {
            throw new RuntimeException('Firebase credentials file is missing or unreadable.');
        }

        return (new Factory)
            ->withServiceAccount($credentialsPath)
            ->createMessaging();
    }
}
