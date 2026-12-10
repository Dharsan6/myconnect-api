<?php

namespace App\Console\Commands;

use App\Enums\Availability;
use App\Enums\CallInitiationState;
use App\Enums\CallStatus;
use App\Enums\Disposition;
use App\Models\Call;
use App\Models\Scopes\BranchScope;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Safely clears explicitly tagged synthetic demo calls for a single employee in local/testing
 * environments. Real call history and pending outcomes are intentionally never modified.
 */
class DemoResetCalls extends Command
{
    protected $signature = 'demo:reset-calls
        {userId : Target employee user ID}
        {--delete-synthetic : Delete explicitly tagged synthetic demo calls instead of resetting them}';

    protected $description = 'Clear pending outcomes and active demo calls for one employee (local/testing only)';

    public function handle(): int
    {
        if (! app()->environment(['local', 'testing'])) {
            $this->error('demo:reset-calls is restricted to local and testing environments.');

            return self::FAILURE;
        }

        $userId = (int) $this->argument('userId');
        $deleteSynthetic = (bool) $this->option('delete-synthetic');

        $exists = User::query()->whereKey($userId)->exists();
        if (! $exists) {
            $this->error("User #{$userId} not found.");

            return self::FAILURE;
        }

        $result = BranchScope::withoutBranchScope(function () use ($userId, $deleteSynthetic): array {
            return DB::transaction(function () use ($userId, $deleteSynthetic): array {
                /** @var User $employee */
                $employee = User::query()->whereKey($userId)->lockForUpdate()->firstOrFail();

                $syntheticCalls = static function () use ($employee) {
                    return Call::query()
                        ->where('employee_id', $employee->id)
                        ->where(function ($q): void {
                            $q->where('client_request_id', 'like', 'demo-%')
                                ->orWhere('client_request_id', 'like', 'sim-%');
                        });
                };

                $deletedSynthetic = 0;
                if ($deleteSynthetic) {
                    $callsToDelete = $syntheticCalls()
                        ->lockForUpdate()
                        ->get();

                    foreach ($callsToDelete as $call) {
                        $call->delete();
                        $deletedSynthetic++;
                    }
                }

                $nowUtc = CarbonImmutable::now('UTC');

                $clearedPending = $syntheticCalls()
                    ->where('disposition_required', true)
                    ->whereNull('disposition_saved_at')
                    ->update([
                        'disposition_required' => false,
                        'disposition' => Disposition::NotInterested->value,
                        'disposition_saved_at' => $nowUtc,
                        'notes' => 'Cleared via demo:reset-calls',
                    ]);

                $clearedActive = $syntheticCalls()
                    ->where(function ($q): void {
                        $q->whereIn('status', [
                            CallStatus::Reserved->value,
                            CallStatus::Connecting->value,
                            CallStatus::Answered->value,
                        ])->orWhereIn('initiation_state', [
                            CallInitiationState::Claiming->value,
                            CallInitiationState::Ambiguous->value,
                        ])->orWhere(function ($q2): void {
                            $q2->whereNotNull('dial_started_at')
                                ->whereNull('b_leg_reconciled_at');
                        });
                    })
                    ->update([
                        'status' => CallStatus::Ended->value,
                        'initiation_state' => CallInitiationState::Initiated->value,
                        'ended_at' => $nowUtc,
                        'b_leg_reconciled_at' => $nowUtc,
                        'disposition_required' => false,
                    ]);

                $hasRealActiveCall = Call::query()
                    ->where('employee_id', $employee->id)
                    ->where('client_request_id', 'not like', 'demo-%')
                    ->where('client_request_id', 'not like', 'sim-%')
                    ->whereIn('status', [
                        CallStatus::Reserved->value,
                        CallStatus::Connecting->value,
                        CallStatus::Answered->value,
                    ])
                    ->exists();

                if ($employee->availability === Availability::OnACall && ! $hasRealActiveCall) {
                    $employee->forceFill(['availability' => Availability::Available])->save();
                }

                return [
                    'cleared_pending' => $clearedPending,
                    'cleared_active' => $clearedActive,
                    'deleted_synthetic' => $deletedSynthetic,
                ];
            });
        });

        $this->info(sprintf(
            'Reset calls for User #%d: %d pending outcome(s) cleared, %d active/unresolved call(s) closed, %d synthetic call(s) deleted.',
            $userId,
            $result['cleared_pending'],
            $result['cleared_active'],
            $result['deleted_synthetic'],
        ));

        return self::SUCCESS;
    }
}
