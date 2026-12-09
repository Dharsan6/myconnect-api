<?php

namespace App\Services;

use App\Contracts\PlivoClient;
use App\Enums\CallDirection;
use App\Enums\CallInitiationState;
use App\Enums\CallStatus;
use App\Enums\Role;
use App\Exceptions\DispositionRequired;
use App\Exceptions\EmployeeBusy;
use App\Jobs\StartPlivoCall;
use App\Models\Call;
use App\Models\FollowUp;
use App\Models\Lead;
use App\Models\Scopes\BranchScope;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Single authoritative service for reserving outbound calls across all entry points
 * (mobile API and web clients). Enforces atomic employee row locking, idempotency,
 * mandatory pending-disposition blocking, active-call busy blocking, and target resolution.
 */
class StartOutboundCall
{
    /**
     * Reserve an outbound call for the given employee or return an existing idempotent reservation.
     *
     * @return array{call: Call, created: bool}
     *
     * @throws AuthorizationException
     * @throws DispositionRequired
     * @throws EmployeeBusy
     * @throws ModelNotFoundException
     * @throws ValidationException
     */
    public function execute(
        User $employee,
        string $clientRequestId,
        ?int $leadId = null,
        ?int $followUpId = null,
        ?string $phone = null,
    ): array {
        $normalizedRequestId = strtolower(trim($clientRequestId));
        if (! Str::isUuid($normalizedRequestId)) {
            throw ValidationException::withMessages([
                'client_request_id' => ['The client_request_id field must be a valid UUID.'],
            ]);
        }

        $this->assertExactlyOneTarget($leadId, $followUpId, $phone);

        if ($employee->role !== Role::SuperAdmin && $employee->branch_id === null) {
            throw new AuthorizationException('User has no valid branch context.');
        }

        $result = DB::transaction(function () use ($employee, $normalizedRequestId, $leadId, $followUpId, $phone): array {
            /** @var User $lockedEmployee */
            $lockedEmployee = User::query()
                ->whereKey($employee->id)
                ->lockForUpdate()
                ->firstOrFail();

            // 1. Idempotent retry check (current read via lockForUpdate)
            $existingCall = Call::query()
                ->withoutGlobalScope(BranchScope::class)
                ->where('employee_id', $lockedEmployee->id)
                ->where('client_request_id', $normalizedRequestId)
                ->lockForUpdate()
                ->first();

            if ($existingCall !== null) {
                return [
                    'call' => $existingCall->load('customer:id,branch_id,name,phone'),
                    'created' => false,
                ];
            }

            // 2. Mandatory pending-disposition block
            $pendingCallId = Call::query()
                ->withoutGlobalScope(BranchScope::class)
                ->where('employee_id', $lockedEmployee->id)
                ->pendingOutcome()
                ->lockForUpdate()
                ->latest('id')
                ->value('id');

            if ($pendingCallId !== null) {
                throw new DispositionRequired($pendingCallId);
            }

            // 3. Active call block (reserved, connecting, answered)
            $hasActiveCall = Call::query()
                ->withoutGlobalScope(BranchScope::class)
                ->where('employee_id', $lockedEmployee->id)
                ->whereIn('status', [
                    CallStatus::Reserved->value,
                    CallStatus::Connecting->value,
                    CallStatus::Answered->value,
                ])
                ->lockForUpdate()
                ->exists();

            if ($hasActiveCall) {
                throw new EmployeeBusy();
            }

            // 3b. Block while previous call has unresolved initiation or delayed B-leg reconciliation
            $hasUnresolvedTelephonyCall = Call::query()
                ->withoutGlobalScope(BranchScope::class)
                ->where('employee_id', $lockedEmployee->id)
                ->where(function ($query): void {
                    $query->whereIn('initiation_state', [
                        CallInitiationState::Claiming->value,
                        CallInitiationState::Ambiguous->value,
                    ])->orWhere(function ($q): void {
                        $q->whereNotNull('dial_started_at')
                            ->whereNull('b_leg_reconciled_at');
                    });
                })
                ->lockForUpdate()
                ->exists();

            if ($hasUnresolvedTelephonyCall) {
                throw new EmployeeBusy('Previous call outcome is still awaiting telephony reconciliation.');
            }

            if ($lockedEmployee->registered_phone === null || trim($lockedEmployee->registered_phone) === '') {
                throw ValidationException::withMessages([
                    'employee' => ['Employee does not have a registered phone number.'],
                ]);
            }

            // 4. Target authorization and server-side phone/customer resolution
            $resolved = $this->resolveTarget($lockedEmployee, $leadId, $followUpId, $phone);

            // 5. Create reserved outbound call
            $call = Call::query()->create([
                'branch_id' => $resolved['branch_id'],
                'employee_id' => $lockedEmployee->id,
                'lead_id' => $resolved['lead_id'],
                'customer_id' => $resolved['customer_id'],
                'follow_up_id' => $resolved['follow_up_id'],
                'direction' => CallDirection::Outbound,
                'status' => CallStatus::Reserved,
                'client_request_id' => $normalizedRequestId,
                'counterparty_phone' => $resolved['phone'],
                'started_at' => CarbonImmutable::now('UTC'),
                'disposition_required' => false,
            ]);

            return [
                'call' => $call->load('customer:id,branch_id,name,phone'),
                'created' => true,
            ];
        });

        // Dispatch queued telephony initiation strictly after commit and only for new reservations
        if ($result['created']) {
            StartPlivoCall::dispatch($result['call']->id);
        }

        return $result;
    }

    private function assertExactlyOneTarget(?int $leadId, ?int $followUpId, ?string $phone): void
    {
        $provided = count(array_filter([
            $leadId !== null,
            $followUpId !== null,
            $phone !== null && trim($phone) !== '',
        ]));

        if ($provided !== 1) {
            throw ValidationException::withMessages([
                'target' => ['Provide exactly one of lead_id, follow_up_id, or phone.'],
            ]);
        }
    }

    /**
     * @return array{branch_id: int, lead_id: int|null, customer_id: int|null, follow_up_id: int|null, phone: string}
     */
    private function resolveTarget(User $employee, ?int $leadId, ?int $followUpId, ?string $phone): array
    {
        if ($leadId !== null) {
            $lead = BranchScope::withoutBranchScope(function () use ($employee, $leadId): ?Lead {
                $query = Lead::query()->with('customer:id,branch_id,name,phone')->whereKey($leadId);
                if ($employee->role !== Role::SuperAdmin) {
                    $query->where('branch_id', $employee->branch_id);
                }

                return $query->first();
            });

            if ($lead === null) {
                throw (new ModelNotFoundException())->setModel(Lead::class, [$leadId]);
            }

            Gate::forUser($employee)->authorize('view', $lead);

            $customerPhone = $lead->customer?->phone;
            if ($customerPhone === null || trim($customerPhone) === '') {
                throw ValidationException::withMessages([
                    'lead_id' => ['Selected lead does not have a valid phone number.'],
                ]);
            }

            return [
                'branch_id' => $lead->branch_id,
                'lead_id' => $lead->id,
                'customer_id' => $lead->customer_id,
                'follow_up_id' => null,
                'phone' => $customerPhone,
            ];
        }

        if ($followUpId !== null) {
            $followUp = BranchScope::withoutBranchScope(function () use ($employee, $followUpId): ?FollowUp {
                $query = FollowUp::query()->with('customer:id,branch_id,name,phone')->whereKey($followUpId);
                if ($employee->role !== Role::SuperAdmin) {
                    $query->where('branch_id', $employee->branch_id);
                }

                return $query->first();
            });

            if ($followUp === null) {
                throw (new ModelNotFoundException())->setModel(FollowUp::class, [$followUpId]);
            }

            Gate::forUser($employee)->authorize('view', $followUp);

            $callbackPhone = $followUp->callback_phone ?? $followUp->customer?->phone;
            if ($callbackPhone === null || trim($callbackPhone) === '') {
                throw ValidationException::withMessages([
                    'follow_up_id' => ['Selected follow-up does not have a valid callback phone number.'],
                ]);
            }

            return [
                'branch_id' => $followUp->branch_id,
                'lead_id' => $followUp->lead_id,
                'customer_id' => $followUp->customer_id,
                'follow_up_id' => $followUp->id,
                'phone' => $callbackPhone,
            ];
        }

        $normalizedPhone = trim((string) $phone);
        if (preg_match('/^\+[1-9]\d{6,14}$/', $normalizedPhone) !== 1) {
            throw ValidationException::withMessages([
                'phone' => ['The phone number must be in valid E.164 format.'],
            ]);
        }

        if ($employee->branch_id === null) {
            throw new AuthorizationException('Direct manual dialing requires a valid branch context.');
        }

        return [
            'branch_id' => $employee->branch_id,
            'lead_id' => null,
            'customer_id' => null,
            'follow_up_id' => null,
            'phone' => $normalizedPhone,
        ];
    }
}
