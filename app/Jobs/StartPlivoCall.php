<?php

namespace App\Jobs;

use App\Contracts\PlivoClient;
use App\Enums\CallStatus;
use App\Models\Call;
use App\Models\Scopes\BranchScope;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

class StartPlivoCall implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(
        public readonly int $callId,
    ) {}

    public function handle(PlivoClient $plivoClient): void
    {
        BranchScope::withoutBranchScope(function () use ($plivoClient): void {
            DB::transaction(function () use ($plivoClient): void {
                /** @var Call|null $call */
                $call = Call::query()
                    ->with('employee:id,registered_phone')
                    ->whereKey($this->callId)
                    ->lockForUpdate()
                    ->first();

                if ($call === null) {
                    return;
                }

                // Idempotency guard: never initiate a duplicate provider request.
                if ($call->status !== CallStatus::Reserved || $call->employee_leg_uuid !== null) {
                    return;
                }

                $employeePhone = $call->employee?->registered_phone;
                $customerPhone = $call->counterparty_phone;

                if ($employeePhone === null || $employeePhone === '' || $customerPhone === null || $customerPhone === '') {
                    return;
                }

                $providerUuid = $plivoClient->initiateOutboundCall($call, $employeePhone, $customerPhone);

                if ($providerUuid !== null && $providerUuid !== '') {
                    $call->forceFill([
                        'employee_leg_uuid' => $providerUuid,
                    ])->save();
                }
            });
        });
    }
}
