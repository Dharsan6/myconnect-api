<?php

namespace App\Listeners\Push;

use App\Enums\CallStatus;
use App\Enums\PushNotificationType;
use App\Events\InboundCallReceived;
use App\Jobs\SendPushNotificationJob;
use Illuminate\Support\Facades\DB;

class SendInboundCallPush
{
    public function handle(InboundCallReceived $event): void
    {
        $call = $event->call;

        if ($call->employee_id === null || ! in_array($call->status, [CallStatus::Reserved, CallStatus::Connecting], true)) {
            return;
        }

        $userId = $call->employee_id;
        $callId = (string) $call->id;

        DB::afterCommit(static function () use ($userId, $callId): void {
            SendPushNotificationJob::dispatch($userId, PushNotificationType::InboundCall->value, $callId);
        });
    }
}
