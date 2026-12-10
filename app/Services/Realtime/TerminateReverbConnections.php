<?php

namespace App\Services\Realtime;

use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Requests Laravel Reverb / Pusher server to close active WebSocket connections
 * for a deactivated or fully logged-out user when using Reverb.
 */
class TerminateReverbConnections
{
    public function __construct(
        private readonly BroadcastManager $broadcastManager,
    ) {}

    public function forUser(int $userId): void
    {
        if (config('broadcasting.default') !== 'reverb') {
            return;
        }

        try {
            $driver = $this->broadcastManager->driver('reverb');
            if (method_exists($driver, 'getPusher')) {
                $pusher = $driver->getPusher();
                if (method_exists($pusher, 'terminateUserConnections')) {
                    $pusher->terminateUserConnections((string) $userId);
                }
            }
        } catch (Throwable $e) {
            Log::warning('Unable to send Reverb connection termination request.', [
                'user_id' => $userId,
                'error_class' => $e::class,
            ]);
        }
    }
}
