<?php

namespace App\Console\Commands;

use App\Enums\Availability;
use App\Enums\CallDirection;
use App\Enums\CallInitiationState;
use App\Enums\CallStatus;
use App\Enums\LeadStatus;
use App\Enums\Role;
use App\Models\Branch;
use App\Models\Call;
use App\Models\Customer;
use App\Models\Lead;
use App\Models\Scopes\BranchScope;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Prepares isolated synthetic B7 cross-client demo records in local/testing environments
 * without touching DemoSeeder accounts or placing live Plivo calls.
 */
class PrepareB7DemoCommand extends Command
{
    private const DEMO_EMPLOYEE_EMAIL = 'b7.demo@myconnect.test';

    private const DEMO_EMPLOYEE_CODE = 'DEMO-B7-799';

    private const DEMO_EXTENSION = '799';

    private const DEMO_CLIENT_REQUEST_ID = '00000000-0000-4000-8000-00000000b701';

    protected $signature = 'demo:b7-pending-call {--cleanup : Remove only B7 synthetic demonstration records}';

    protected $description = 'Prepare or clean up isolated synthetic B7 cross-client pending-disposition demo data (local/testing only)';

    public function handle(): int
    {
        if (! app()->environment(['local', 'testing'])) {
            $this->error('B7 demonstration data command is strictly disabled outside local/testing environments.');

            return self::FAILURE;
        }

        if ($this->option('cleanup')) {
            return $this->cleanup();
        }

        $result = BranchScope::withoutBranchScope(function (): array {
            return DB::transaction(function (): array {
                $branch = Branch::query()->firstOrCreate(
                    ['code' => 'B7-DEMO'],
                    ['name' => 'B7 Demo Branch', 'timezone' => 'Asia/Kolkata'],
                );

                $employee = User::query()->where('email', self::DEMO_EMPLOYEE_EMAIL)->first();
                if ($employee === null) {
                    $employee = User::query()->create([
                        'branch_id' => $branch->id,
                        'team_id' => null,
                        'role' => Role::Employee,
                        'name' => 'B7 Demo Telecaller',
                        'email' => self::DEMO_EMPLOYEE_EMAIL,
                        'employee_code' => self::DEMO_EMPLOYEE_CODE,
                        'password' => Hash::make(Str::random(24)),
                        'extension' => self::DEMO_EXTENSION,
                        'registered_phone' => '+919000000799',
                        'availability' => Availability::Available,
                    ]);
                }

                // Clear prior B7 demo calls and tokens for clean repeatability
                Call::query()->where('employee_id', $employee->id)->delete();
                $employee->tokens()->where('name', 'b7-demo-token')->delete();

                $customer = Customer::query()->firstOrCreate(
                    [
                        'branch_id' => $branch->id,
                        'phone' => '+919800000799',
                    ],
                    [
                        'name' => 'B7 Synthetic Customer',
                        'email' => 'b7.customer@example.in',
                        'city' => 'Bengaluru',
                        'tags' => ['b7-demo'],
                    ],
                );

                $lead = Lead::query()->firstOrCreate(
                    [
                        'branch_id' => $branch->id,
                        'customer_id' => $customer->id,
                        'assigned_to' => $employee->id,
                    ],
                    [
                        'status' => LeadStatus::Contacted,
                        'next_action' => 'B7 Cross-Client Blocking Demo',
                        'next_action_at' => CarbonImmutable::now('UTC')->addHour(),
                        'source' => 'b7-synthetic-demo',
                        'notes' => 'Synthetic lead for B7 demonstration only.',
                    ],
                );

                $nowUtc = CarbonImmutable::now('UTC');
                $pendingCall = Call::query()->create([
                    'branch_id' => $branch->id,
                    'employee_id' => $employee->id,
                    'lead_id' => $lead->id,
                    'customer_id' => $customer->id,
                    'direction' => CallDirection::Outbound,
                    'status' => CallStatus::Ended,
                    'client_request_id' => self::DEMO_CLIENT_REQUEST_ID,
                    'initiation_state' => CallInitiationState::Initiated,
                    'dial_started_at' => $nowUtc->subMinutes(3),
                    'b_leg_reconciled_at' => $nowUtc->subMinutes(2),
                    'counterparty_phone' => $customer->phone,
                    'started_at' => $nowUtc->subMinutes(3),
                    'answered_at' => $nowUtc->subMinutes(3)->addSeconds(8),
                    'ended_at' => $nowUtc->subMinutes(2),
                    'duration_seconds' => 52,
                    'disposition_required' => true,
                    'disposition' => null,
                    'notes' => '[SIMULATED B7 DEMO CALL - NO PLIVO CALL PLACED]',
                    'disposition_saved_at' => null,
                ]);

                $token = $employee->createToken('b7-demo-token')->plainTextToken;

                return [
                    'employee_id' => (string) $employee->id,
                    'lead_id' => (string) $lead->id,
                    'pending_call_id' => (string) $pendingCall->id,
                    'token' => $token,
                ];
            });
        });

        $this->info('Prepared isolated synthetic B7 cross-client demo state (no Plivo calls placed):');
        $this->line('DEMO_EMPLOYEE_ID='.$result['employee_id']);
        $this->line('DEMO_LEAD_ID='.$result['lead_id']);
        $this->line('DEMO_PENDING_CALL_ID='.$result['pending_call_id']);
        $this->line('DEMO_ACCESS_TOKEN='.$result['token']);
        $this->line('NOTE: Clean up after testing with: php artisan demo:b7-pending-call --cleanup');

        return self::SUCCESS;
    }

    private function cleanup(): int
    {
        $removed = BranchScope::withoutBranchScope(function (): int {
            return DB::transaction(function (): int {
                $employee = User::query()->where('email', self::DEMO_EMPLOYEE_EMAIL)->first();
                if ($employee === null) {
                    return 0;
                }

                $employee->tokens()->delete();
                $deletedCalls = Call::query()->where('employee_id', $employee->id)->delete();
                Lead::query()->where('assigned_to', $employee->id)->where('source', 'b7-synthetic-demo')->delete();
                Customer::query()->where('email', 'b7.customer@example.in')->delete();

                $branchId = $employee->branch_id;
                $employee->delete();

                if ($branchId !== null) {
                    Branch::query()
                        ->whereKey($branchId)
                        ->where('name', 'B7 Demo Branch')
                        ->whereDoesntHave('users')
                        ->whereDoesntHave('customers')
                        ->whereDoesntHave('calls')
                        ->delete();
                }

                return $deletedCalls;
            });
        });

        $this->info("Cleaned up B7 synthetic demonstration records (removed {$removed} simulated call(s)).");

        return self::SUCCESS;
    }
}
