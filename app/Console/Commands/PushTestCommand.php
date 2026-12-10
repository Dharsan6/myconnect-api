<?php

namespace App\Console\Commands;

use App\Contracts\PushNotifier;
use App\Enums\PushNotificationType;
use App\Models\Call;
use App\Models\FollowUp;
use App\Models\Lead;
use App\Models\Scopes\BranchScope;
use App\Models\User;
use App\Policies\CallPolicy;
use App\Policies\FollowUpPolicy;
use App\Policies\LeadPolicy;
use App\Services\Push\FakePushNotifier;
use Illuminate\Console\Command;

class PushTestCommand extends Command
{
    protected $signature = 'push:test
        {userId : Target employee user ID}
        {type : Notification type (lead_assigned|follow_up_due|missed_call|pending_outcome|inbound_call)}
        {id : Authorized CRM/call/follow-up record ID}
        {--live : Send an actual FCM message when FIREBASE_LIVE_ENABLED=true}
        {--force : Skip interactive confirmation prompt when --live is passed}';

    protected $description = 'Safely validate authorization and test a MY CONNECT data-only FCM notification.';

    public function handle(
        LeadPolicy $leadPolicy,
        FollowUpPolicy $followUpPolicy,
        CallPolicy $callPolicy,
        PushNotifier $notifier,
    ): int {
        $type = PushNotificationType::tryFrom((string) $this->argument('type'));
        if ($type === null) {
            $this->error('Invalid notification type. Allowed: '.implode(', ', array_column(PushNotificationType::cases(), 'value')));

            return self::FAILURE;
        }

        $user = User::query()->whereKey((int) $this->argument('userId'))->first();
        if ($user === null || ! $user->is_active) {
            $this->error('Target user does not exist or is inactive.');

            return self::FAILURE;
        }

        $recordId = (int) $this->argument('id');
        if ($recordId <= 0) {
            $this->error('Record id must be a positive integer.');

            return self::FAILURE;
        }

        $authorized = BranchScope::withoutBranchScope(function () use ($type, $recordId, $user, $leadPolicy, $followUpPolicy, $callPolicy): bool {
            return match ($type) {
                PushNotificationType::LeadAssigned => ($lead = Lead::query()->whereKey($recordId)->first()) !== null
                    && $leadPolicy->view($user, $lead),
                PushNotificationType::FollowUpDue, PushNotificationType::MissedCall => ($fu = FollowUp::query()->whereKey($recordId)->first()) !== null
                    && $followUpPolicy->view($user, $fu),
                PushNotificationType::PendingOutcome, PushNotificationType::InboundCall => ($call = Call::query()->whereKey($recordId)->first()) !== null
                    && $callPolicy->view($user, $call),
            };
        });

        if (! $authorized) {
            $this->error("User {$user->id} is not authorized to access {$type->value} record {$recordId}.");

            return self::FAILURE;
        }

        $deviceCount = $user->deviceTokens()->count();
        $liveMode = (bool) $this->option('live');
        $firebaseLiveEnabled = (bool) config('services.firebase.live_enabled', false);

        if (! $liveMode || ! $firebaseLiveEnabled) {
            $simulator = new FakePushNotifier;
            $result = $simulator->sendToUser($user, $type, (string) $recordId);

            $this->info(sprintf(
                '[SIMULATED] Payload {"type":"%s","id":"%s"} validated for user %d (%d registered device(s); delivered=%d, simulated=%s, FIREBASE_LIVE_ENABLED=%s).',
                $type->value,
                (string) $recordId,
                $user->id,
                $deviceCount,
                $result->deliveredCount,
                $result->simulated ? 'true' : 'false',
                $firebaseLiveEnabled ? 'true' : 'false',
            ));

            return self::SUCCESS;
        }

        if ($deviceCount === 0) {
            $this->warn("User {$user->id} has zero registered device tokens; nothing to deliver.");

            return self::FAILURE;
        }

        if (! $this->option('force') && ! $this->confirm("Send LIVE FCM push {\"type\":\"{$type->value}\",\"id\":\"{$recordId}\"} to user {$user->id} ({$deviceCount} device(s))?", false)) {
            $this->info('Cancelled live push delivery.');

            return self::SUCCESS;
        }

        $result = $notifier->sendToUser($user, $type, (string) $recordId);
        $this->info(sprintf(
            'Live FCM attempt completed for user %d: delivered=%d, deleted_unregistered=%d, skipped=%s.',
            $user->id,
            $result->deliveredCount,
            $result->deletedUnregisteredCount,
            $result->skipped ? 'true' : 'false',
        ));

        return self::SUCCESS;
    }
}
