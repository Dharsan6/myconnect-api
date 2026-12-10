<?php

namespace App\Listeners\Push;

use App\Enums\FollowUpStatus;
use App\Enums\PushNotificationType;
use App\Events\FollowUpDue;
use App\Jobs\SendPushNotificationJob;
use Illuminate\Support\Facades\DB;

class SendFollowUpDuePush
{
    public function handle(FollowUpDue $event): void
    {
        $followUp = $event->followUp;

        if ($followUp->assigned_to === null || $followUp->queue !== null) {
            return;
        }

        if ($followUp->status === FollowUpStatus::Completed) {
            return;
        }

        $userId = $followUp->assigned_to;
        $followUpId = (string) $followUp->id;

        DB::afterCommit(static function () use ($userId, $followUpId): void {
            SendPushNotificationJob::dispatch($userId, PushNotificationType::FollowUpDue->value, $followUpId);
        });
    }
}
