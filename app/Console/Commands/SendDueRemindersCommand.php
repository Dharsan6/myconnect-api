<?php

namespace App\Console\Commands;

use App\Services\Push\SendScheduledPushReminders;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

class SendDueRemindersCommand extends Command
{
    protected $signature = 'notifications:send-reminders';

    protected $description = 'Dispatch scheduled follow-up due reminders and hourly pending-outcome push reminders.';

    public function handle(SendScheduledPushReminders $reminders): int
    {
        $nowUtc = CarbonImmutable::now('UTC');
        $timezone = (string) config('myconnect.business_timezone', 'Asia/Kolkata');

        $counts = $reminders->execute($nowUtc);

        $this->info(sprintf(
            '[%s] Dispatched %d follow_up_due reminder(s) and %d pending_outcome reminder(s).',
            $nowUtc->setTimezone($timezone)->toIso8601String(),
            $counts['follow_up_reminders'],
            $counts['pending_outcome_reminders'],
        ));

        return self::SUCCESS;
    }
}
