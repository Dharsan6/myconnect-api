<?php

namespace App\Listeners\Push;

use App\Enums\PushNotificationType;
use App\Events\LeadAssigned;
use App\Jobs\SendPushNotificationJob;
use Illuminate\Support\Facades\DB;

class SendLeadAssignedPush
{
    public function handle(LeadAssigned $event): void
    {
        $userId = $event->assignedToUserId;
        $leadId = (string) $event->lead->id;

        DB::afterCommit(static function () use ($userId, $leadId): void {
            SendPushNotificationJob::dispatch($userId, PushNotificationType::LeadAssigned->value, $leadId);
        });
    }
}
