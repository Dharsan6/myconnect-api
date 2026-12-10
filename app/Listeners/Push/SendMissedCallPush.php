<?php

namespace App\Listeners\Push;

use App\Enums\PushNotificationType;
use App\Events\MissedCallCreated;
use App\Jobs\SendPushNotificationJob;
use Illuminate\Support\Facades\DB;

class SendMissedCallPush
{
    public function handle(MissedCallCreated $event): void
    {
        $followUp = $event->followUp;

        // Unassigned branch or organization queue callbacks must not trigger employee-specific pushes.
        if ($followUp->assigned_to === null || $followUp->queue !== null) {
            return;
        }

        $userId = $followUp->assigned_to;
        $followUpId = (string) $followUp->id;

        DB::afterCommit(static function () use ($userId, $followUpId): void {
            SendPushNotificationJob::dispatch($userId, PushNotificationType::MissedCall->value, $followUpId);
        });
    }
}
