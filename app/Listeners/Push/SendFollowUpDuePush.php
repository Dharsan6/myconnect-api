<?php

namespace App\Listeners\Push;

use App\Enums\FollowUpReason;
use App\Enums\FollowUpStatus;
use App\Enums\PushNotificationType;
use App\Events\FollowUpChanged;
use App\Events\FollowUpDue;
use App\Jobs\SendPushNotificationJob;
use Illuminate\Support\Facades\DB;

class SendFollowUpDuePush
{
    public function handle(FollowUpDue|FollowUpChanged $event): void
    {
        $followUp = $event->followUp;

        if ($followUp->assigned_to === null || $followUp->queue !== null) {
            return;
        }

        if ($followUp->status === FollowUpStatus::Completed) {
            return;
        }

        if ($event instanceof FollowUpChanged) {
            // MissedCallCreated handles MissedCall pushes; complete/reschedule do not push here.
            if (
                ! in_array($event->action, ['created', 'reassigned'], true)
                || $followUp->reason === FollowUpReason::MissedCall
            ) {
                return;
            }
        }

        $userId = $followUp->assigned_to;
        $followUpId = (string) $followUp->id;

        DB::afterCommit(static function () use ($userId, $followUpId): void {
            SendPushNotificationJob::dispatch($userId, PushNotificationType::FollowUpDue->value, $followUpId);
        });
    }
}
