<?php

namespace App\Console\Commands;

use App\Services\Telephony\RecoverUnprocessedWebhookEvents;
use Illuminate\Console\Command;

class RecoverUnprocessedWebhookEventsCommand extends Command
{
    protected $signature = 'webhooks:recover-unprocessed {--stale-seconds=10 : Minimum age since last dispatch before re-queueing}';

    protected $description = 'Re-dispatch persisted Plivo webhook events that remain unprocessed';

    public function handle(RecoverUnprocessedWebhookEvents $recovery): int
    {
        $count = $recovery->recover((int) $this->option('stale-seconds'));

        $this->info("Re-dispatched {$count} unprocessed webhook event(s).");

        return self::SUCCESS;
    }
}
