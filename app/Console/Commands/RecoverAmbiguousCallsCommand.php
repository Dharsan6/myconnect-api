<?php

namespace App\Console\Commands;

use App\Exceptions\PlivoAmbiguousFailureException;
use App\Models\Call;
use App\Models\Scopes\BranchScope;
use App\Services\Telephony\RecoverAmbiguousCall;
use Illuminate\Console\Command;

class RecoverAmbiguousCallsCommand extends Command
{
    protected $signature = 'calls:recover-ambiguous
                            {call_id : Call ID requiring controlled reconciliation}
                            {--confirmed-in-plivo-console : Explicitly assert that an operator verified in Plivo Console that no call is queued or active}';

    protected $description = 'Controlled single-call reconciliation requiring verified Plivo termination or explicit operator confirmation';

    public function handle(RecoverAmbiguousCall $recovery): int
    {
        $callId = (int) $this->argument('call_id');
        $operatorConfirmed = (bool) $this->option('confirmed-in-plivo-console');

        $call = BranchScope::withoutBranchScope(
            fn (): ?Call => Call::query()->whereKey($callId)->first()
        );

        if ($call === null) {
            $this->error("Call {$callId} not found.");

            return self::FAILURE;
        }

        try {
            $result = $recovery->recover(
                call: $call,
                operatorConfirmedNoActiveCall: $operatorConfirmed,
                reason: $operatorConfirmed ? 'operator_console_confirmed_recovery' : 'provider_cdr_verified_recovery',
            );
        } catch (PlivoAmbiguousFailureException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Call {$result?->id} reconciled with status={$result?->status->value}.");

        return self::SUCCESS;
    }
}
