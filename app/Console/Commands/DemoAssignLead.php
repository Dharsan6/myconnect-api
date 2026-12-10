<?php

namespace App\Console\Commands;

use App\Models\Lead;
use App\Models\Scopes\BranchScope;
use App\Models\User;
use App\Services\AssignLead;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Console\Command;

/**
 * Assigns a lead to an employee via the authoritative AssignLead domain service,
 * preserving branch isolation and dispatching LeadAssigned (FCM + Reverb) after commit.
 */
class DemoAssignLead extends Command
{
    protected $signature = 'demo:assign-lead
        {leadId : ID of the lead to assign}
        {userId : ID of the target employee or team member in the same branch}';

    protected $description = 'Assign a lead to an employee via AssignLead and trigger push + realtime notifications';

    public function handle(AssignLead $assignLead): int
    {
        $leadId = (int) $this->argument('leadId');
        $userId = (int) $this->argument('userId');

        /** @var Lead|null $lead */
        $lead = BranchScope::withoutBranchScope(static fn () => Lead::query()->whereKey($leadId)->first());
        if ($lead === null) {
            $this->error("Lead #{$leadId} was not found.");

            return self::FAILURE;
        }

        /** @var User|null $assignee */
        $assignee = User::query()->whereKey($userId)->first();
        if ($assignee === null) {
            $this->error("User #{$userId} was not found.");

            return self::FAILURE;
        }

        $wasSameAssignee = $lead->assigned_to === $assignee->id;

        try {
            $assignLead->execute($lead, $assignee);
        } catch (AuthorizationException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if ($wasSameAssignee) {
            $this->info("Lead #{$lead->id} is already assigned to {$assignee->name} (User #{$assignee->id}).");
        } else {
            $this->info("Assigned Lead #{$lead->id} to {$assignee->name} (User #{$assignee->id}, Branch #{$assignee->branch_id}); lead_assigned push & broadcast queued.");
        }

        return self::SUCCESS;
    }
}
