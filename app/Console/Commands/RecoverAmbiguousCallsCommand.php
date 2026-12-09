<?php

namespace App\Console\Commands;

use App\Enums\CallInitiationState;
use App\Enums\CallStatus;
use App\Models\Call;
use App\Models\Scopes\BranchScope;
use App\Services\Telephony\RecoverAmbiguousCall;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

class RecoverAmbiguousCallsCommand extends Command
{
    protected $signature = 'calls:recover-ambiguous {--minutes=5 : Minimum age in minutes before failing stuck calls}';

    protected $description = 'Safely fail reserved calls stuck in claiming or ambiguous Plivo initiation without redialing';

    public function handle(RecoverAmbiguousCall $recovery): int
    {
        $cutoff = CarbonImmutable::now('UTC')->subMinutes(max(1, (int) $this->option('minutes')));

        $recovered = 0;
        BranchScope::withoutBranchScope(function () use ($cutoff, $recovery, &$recovered): void {
            $calls = Call::query()
                ->where('status', CallStatus::Reserved)
                ->whereIn('initiation_state', [
                    CallInitiationState::Ambiguous->value,
                    CallInitiationState::Claiming->value,
                ])
                ->whereNull('employee_leg_uuid')
                ->where(function ($query) use ($cutoff): void {
                    $query->where('initiation_claimed_at', '<=', $cutoff)
                        ->orWhere('updated_at', '<=', $cutoff);
                })
                ->get();

            foreach ($calls as $call) {
                $result = $recovery->recoverAsFailed($call, 'stale_initiation_timeout_recovery');
                if ($result !== null && $result->status === CallStatus::Failed) {
                    $recovered++;
                }
            }
        });

        $this->info("Recovered {$recovered} stuck outbound call(s).");

        return self::SUCCESS;
    }
}
