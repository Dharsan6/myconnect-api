<?php

namespace App\Services;

use App\Enums\Disposition;
use App\Enums\FollowUpReason;
use App\Enums\FollowUpStatus;
use App\Enums\InteractionType;
use App\Enums\LeadStatus;
use App\Events\CallUpdated;
use App\Events\FollowUpChanged;
use App\Models\Call;
use App\Models\FollowUp;
use App\Models\Interaction;
use App\Models\Lead;
use App\Models\Scopes\BranchScope;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class SaveCallDisposition
{
    /**
     * Atomically persist a call's business disposition, interaction timeline entry,
     * optional callback follow-up, and associated lead status update, clearing the
     * employee's pending-disposition block only when all writes succeed.
     *
     * Lock ordering: users row -> calls row -> lead row (consistent with StartOutboundCall).
     */
    public function execute(
        Call $call,
        User $actor,
        Disposition $disposition,
        ?string $notes = null,
        ?string $callbackAt = null,
    ): Call {
        Gate::forUser($actor)->authorize('submitDisposition', $call);

        /** @var array{call: Call, follow_up: FollowUp|null} $result */
        $result = DB::transaction(function () use ($call, $actor, $disposition, $notes, $callbackAt): array {
            // 1. Lock employee row first (matches StartOutboundCall lock ordering)
            /** @var User $lockedEmployee */
            $lockedEmployee = User::query()
                ->whereKey($call->employee_id)
                ->lockForUpdate()
                ->firstOrFail();

            // 2. Lock call row second
            /** @var Call $lockedCall */
            $lockedCall = Call::query()
                ->withoutGlobalScope(BranchScope::class)
                ->whereKey($call->id)
                ->lockForUpdate()
                ->firstOrFail();

            // 3. Recheck ownership and disposition eligibility under lock
            if ($lockedCall->employee_id !== $actor->id) {
                throw new AuthorizationException('Only the call owner may submit its disposition.');
            }

            if (! $lockedCall->disposition_required) {
                throw ValidationException::withMessages([
                    'disposition' => ['This call does not require a disposition.'],
                ]);
            }

            if ($lockedCall->disposition_saved_at !== null) {
                throw ValidationException::withMessages([
                    'disposition' => ['The disposition for this call has already been saved.'],
                ]);
            }

            $callbackAtUtc = null;
            if ($disposition === Disposition::CallbackRequested) {
                if ($callbackAt === null || trim($callbackAt) === '') {
                    throw ValidationException::withMessages([
                        'callback_at' => ['The callback_at field is required when disposition is callback_requested.'],
                    ]);
                }

                $callbackAtUtc = CarbonImmutable::parse($callbackAt)->utc();
                if (! $callbackAtUtc->isFuture()) {
                    throw ValidationException::withMessages([
                        'callback_at' => ['The callback_at field must be a future date and time.'],
                    ]);
                }
            } elseif ($callbackAt !== null && trim($callbackAt) !== '') {
                throw ValidationException::withMessages([
                    'callback_at' => ['The callback_at field must be omitted unless disposition is callback_requested.'],
                ]);
            }

            $nowUtc = CarbonImmutable::now('UTC');
            $trimmedNotes = $notes !== null ? trim($notes) : null;
            $effectiveNotes = $trimmedNotes !== '' ? $trimmedNotes : null;

            // 4. Persist disposition & clear pending-outcome block (disposition_saved_at != null)
            $lockedCall->forceFill([
                'disposition' => $disposition,
                'notes' => $effectiveNotes ?? $lockedCall->notes,
                'disposition_saved_at' => $nowUtc,
            ])->save();

            // 5. Create Interaction timeline entry (supports customer_id = null for direct-phone calls)
            Interaction::query()->create([
                'branch_id' => $lockedCall->branch_id,
                'customer_id' => $lockedCall->customer_id,
                'type' => InteractionType::Call,
                'call_id' => $lockedCall->id,
                'follow_up_id' => null,
                'employee_id' => $lockedEmployee->id,
                'summary' => $this->buildSummary($disposition, $effectiveNotes),
                'occurred_at' => $nowUtc,
            ]);

            // 6. Create callback follow-up if requested (enforces unique source_call_id)
            $createdFollowUp = null;
            if ($disposition === Disposition::CallbackRequested && $callbackAtUtc !== null) {
                $createdFollowUp = FollowUp::query()->create([
                    'branch_id' => $lockedCall->branch_id,
                    'assigned_to' => $lockedEmployee->id,
                    'queue' => null,
                    'lead_id' => $lockedCall->lead_id,
                    'customer_id' => $lockedCall->customer_id,
                    'callback_phone' => $lockedCall->counterparty_phone,
                    'due_at' => $callbackAtUtc,
                    'status' => FollowUpStatus::Scheduled,
                    'reason' => FollowUpReason::CallbackRequested,
                    'notes' => $effectiveNotes,
                    'source_call_id' => $lockedCall->id,
                ]);
            }

            // 7. Update associated lead status when present
            if ($lockedCall->lead_id !== null) {
                $lead = Lead::query()
                    ->withoutGlobalScope(BranchScope::class)
                    ->whereKey($lockedCall->lead_id)
                    ->lockForUpdate()
                    ->first();

                if ($lead !== null) {
                    $leadAttributes = [
                        'status' => $this->mapLeadStatus($disposition),
                        'last_contacted_at' => $nowUtc,
                    ];

                    if ($disposition === Disposition::CallbackRequested && $callbackAtUtc !== null) {
                        $leadAttributes['next_action'] = 'Callback requested';
                        $leadAttributes['next_action_at'] = $callbackAtUtc;
                    }

                    $lead->forceFill($leadAttributes)->save();
                }
            }

            return [
                'call' => $lockedCall->fresh(['customer:id,branch_id,name,phone']),
                'follow_up' => $createdFollowUp?->fresh(),
            ];
        });

        CallUpdated::dispatch($result['call']);

        if ($result['follow_up'] !== null) {
            FollowUpChanged::dispatch($result['follow_up'], 'created');
        }

        return $result['call'];
    }

    private function mapLeadStatus(Disposition $disposition): LeadStatus
    {
        return match ($disposition) {
            Disposition::Interested => LeadStatus::Interested,
            Disposition::NotInterested => LeadStatus::NotInterested,
            Disposition::Converted => LeadStatus::Converted,
            Disposition::WrongNumber => LeadStatus::WrongNumber,
            Disposition::CallbackRequested => LeadStatus::CallbackPending,
        };
    }

    private function buildSummary(Disposition $disposition, ?string $notes): string
    {
        $label = match ($disposition) {
            Disposition::Interested => 'Interested',
            Disposition::NotInterested => 'Not interested',
            Disposition::Converted => 'Converted',
            Disposition::WrongNumber => 'Wrong number',
            Disposition::CallbackRequested => 'Callback requested',
        };

        return $notes !== null ? "Call outcome ({$label}): {$notes}" : "Call outcome: {$label}";
    }
}
