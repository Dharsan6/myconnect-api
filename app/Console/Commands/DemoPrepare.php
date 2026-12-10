<?php

namespace App\Console\Commands;

use App\Enums\Availability;
use App\Enums\CallDirection;
use App\Enums\CallInitiationState;
use App\Enums\CallStatus;
use App\Enums\FollowUpQueue;
use App\Enums\FollowUpReason;
use App\Enums\FollowUpStatus;
use App\Enums\LeadStatus;
use App\Models\Branch;
use App\Models\Call;
use App\Models\Customer;
use App\Models\FollowUp;
use App\Models\Lead;
use App\Models\Scopes\BranchScope;
use App\Models\Team;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Idempotently prepares isolated synthetic demo entities (employee, unassigned/assigned leads,
 * due follow-up, and pending disposition call) without touching production or resetting dev DB.
 */
class DemoPrepare extends Command
{
    protected $signature = 'demo:prepare
        {--branch= : Branch ID (defaults to first active branch)}
        {--cleanup : Remove only demo-prep synthetic entities without altering other records}';

    protected $description = 'Prepare or clean up isolated synthetic demo workspace data (local/testing only)';

    public function handle(): int
    {
        if (! app()->environment(['local', 'testing'])) {
            $this->error('demo:prepare is restricted to local and testing environments.');

            return self::FAILURE;
        }

        if ((bool) $this->option('cleanup')) {
            return $this->cleanup();
        }

        $branchOption = $this->option('branch');
        $branch = $branchOption !== null
            ? Branch::query()->whereKey((int) $branchOption)->first()
            : Branch::query()->orderBy('id')->first();

        if ($branch === null) {
            $this->error('No branch available. Run DemoSeeder or create a branch first.');

            return self::FAILURE;
        }

        $team = Team::query()->where('branch_id', $branch->id)->orderBy('id')->first();
        $generatedPassword = 'Demo@'.Str::random(10);

        $summary = BranchScope::withoutBranchScope(function () use ($branch, $team, $generatedPassword): array {
            return DB::transaction(function () use ($branch, $team, $generatedPassword): array {
                $employee = User::query()->where('email', $this->demoEmail($branch->id))->first();
                if ($employee === null) {
                    $extension = $this->findFreeExtension();
                    $employee = User::query()->create([
                        'role' => \App\Enums\Role::Employee,
                        'branch_id' => $branch->id,
                        'team_id' => $team?->id,
                        'name' => 'Demo Prep Employee',
                        'email' => $this->demoEmail($branch->id),
                        'employee_code' => 'DPR'.$extension,
                        'password' => $generatedPassword,
                        'extension' => $extension,
                        'registered_phone' => $this->demoPhone($branch->id, 1),
                        'availability' => Availability::Available,
                        'is_active' => true,
                    ]);
                } else {
                    $employee->forceFill([
                        'branch_id' => $branch->id,
                        'team_id' => $team?->id,
                        'password' => $generatedPassword,
                        'availability' => Availability::Available,
                        'is_active' => true,
                    ])->save();
                }

                $customer = Customer::query()->firstOrCreate(
                    ['branch_id' => $branch->id, 'phone' => $this->demoPhone($branch->id, 1)],
                    [
                        'name' => 'Demo Prep Prospect',
                        'email' => "prospect.demo.branch{$branch->id}@example.invalid",
                        'city' => $branch->city,
                        'tags' => ['demo-prep'],
                    ],
                );

                $assignedLead = Lead::query()->firstOrCreate(
                    ['branch_id' => $branch->id, 'customer_id' => $customer->id, 'source' => "demo-prep-{$branch->id}"],
                    [
                        'assigned_to' => $employee->id,
                        'status' => LeadStatus::New,
                        'next_action' => 'Initial outreach call',
                        'next_action_at' => CarbonImmutable::now('UTC')->addHours(2),
                        'notes' => 'Synthetic demo-prep lead for local showcase',
                    ],
                );

                $unassignedCustomer = Customer::query()->firstOrCreate(
                    ['branch_id' => $branch->id, 'phone' => $this->demoPhone($branch->id, 2)],
                    [
                        'name' => 'Demo Prep Queue Prospect',
                        'email' => "queue.demo.branch{$branch->id}@example.invalid",
                        'city' => $branch->city,
                        'tags' => ['demo-prep'],
                    ],
                );

                $unassignedLead = Lead::query()->firstOrCreate(
                    ['branch_id' => $branch->id, 'customer_id' => $unassignedCustomer->id, 'source' => "demo-prep-queue-{$branch->id}"],
                    [
                        'assigned_to' => null,
                        'status' => LeadStatus::New,
                        'next_action' => 'Assign via demo:assign-lead',
                        'next_action_at' => CarbonImmutable::now('UTC')->addHours(4),
                    ],
                );

                $followUp = FollowUp::query()->firstOrCreate(
                    ['branch_id' => $branch->id, 'assigned_to' => $employee->id, 'callback_phone' => $this->demoPhone($branch->id, 1), 'notes' => "demo-prep-followup-{$branch->id}"],
                    [
                        'queue' => null,
                        'lead_id' => $assignedLead->id,
                        'customer_id' => $customer->id,
                        'due_at' => CarbonImmutable::now('UTC')->addMinutes(30),
                        'status' => FollowUpStatus::Scheduled,
                        'reason' => FollowUpReason::Scheduled,
                    ],
                );

                $pendingCall = Call::query()->updateOrCreate(
                    [
                        'employee_id' => $employee->id,
                        'client_request_id' => "demo-prep-pending-{$branch->id}-{$employee->id}",
                    ],
                    [
                        'branch_id' => $branch->id,
                        'lead_id' => $assignedLead->id,
                        'customer_id' => $customer->id,
                        'direction' => CallDirection::Outbound,
                        'status' => CallStatus::Ended,
                        'initiation_state' => CallInitiationState::Initiated,
                        'counterparty_phone' => $customer->phone,
                        'started_at' => CarbonImmutable::now('UTC')->subMinutes(10),
                        'answered_at' => CarbonImmutable::now('UTC')->subMinutes(9),
                        'ended_at' => CarbonImmutable::now('UTC')->subMinutes(7),
                        'duration_seconds' => 120,
                        'disposition_required' => true,
                        'disposition' => null,
                        'disposition_saved_at' => null,
                        'b_leg_reconciled_at' => CarbonImmutable::now('UTC')->subMinutes(7),
                    ],
                );

                return [
                    'branch_id' => $branch->id,
                    'employee_id' => $employee->id,
                    'email' => $employee->email,
                    'extension' => $employee->extension,
                    'assigned_lead_id' => $assignedLead->id,
                    'unassigned_lead_id' => $unassignedLead->id,
                    'follow_up_id' => $followUp->id,
                    'pending_call_id' => $pendingCall->id,
                ];
            });
        });

        $this->table(
            ['Key', 'Value'],
            [
                ['Branch ID', $summary['branch_id']],
                ['Employee User ID', $summary['employee_id']],
                ['Employee Email', $summary['email']],
                ['Employee Extension', $summary['extension']],
                ['Temporary Password', $generatedPassword],
                ['Assigned Lead ID', $summary['assigned_lead_id']],
                ['Unassigned Lead ID', $summary['unassigned_lead_id']],
                ['Follow-up ID', $summary['follow_up_id']],
                ['Pending Outcome Call ID', $summary['pending_call_id']],
            ],
        );

        return self::SUCCESS;
    }

    private function cleanup(): int
    {
        BranchScope::withoutBranchScope(function (): void {
            DB::transaction(function (): void {
                $employees = User::query()
                    ->where('email', 'like', 'demo.prep.branch.%@myconnect.test')
                    ->get();

                foreach ($employees as $employee) {
                    Call::query()
                        ->where('employee_id', $employee->id)
                        ->where('client_request_id', 'like', 'demo-prep-%')
                        ->delete();
                    FollowUp::query()
                        ->where('assigned_to', $employee->id)
                        ->where('notes', 'like', 'demo-prep-followup-%')
                        ->delete();
                    $employee->tokens()->delete();
                    $employee->delete();
                }

                Lead::query()->where('source', 'like', 'demo-prep-%')->delete();

                Customer::query()
                    ->where(function ($q): void {
                        $q->where('email', 'like', 'prospect.demo.branch%@example.invalid')
                            ->orWhere('email', 'like', 'queue.demo.branch%@example.invalid');
                    })
                    ->whereDoesntHave('leads')
                    ->whereDoesntHave('calls')
                    ->whereDoesntHave('followUps')
                    ->whereDoesntHave('interactions')
                    ->delete();
            });
        });

        $this->info('Cleaned up synthetic demo-prep records without modifying other data.');

        return self::SUCCESS;
    }

    private function findFreeExtension(): string
    {
        $used = User::query()->whereNotNull('extension')->pluck('extension')->flip();
        for ($i = 810; $i <= 9999; $i++) {
            $ext = (string) $i;
            if (! $used->has($ext)) {
                return $ext;
            }
        }

        throw new \RuntimeException('No free extension available for demo:prepare.');
    }

    private function demoEmail(int $branchId): string
    {
        return "demo.prep.branch.{$branchId}@myconnect.test";
    }

    private function demoPhone(int $branchId, int $slot): string
    {
        return '+9198'.str_pad((string) (($branchId * 10) + $slot), 8, '0', STR_PAD_LEFT);
    }
}
