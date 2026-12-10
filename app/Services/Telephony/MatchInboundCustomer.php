<?php

namespace App\Services\Telephony;

use App\Models\Customer;
use App\Models\Lead;
use App\Models\Scopes\BranchScope;
use App\Models\User;
use App\Policies\CustomerPolicy;
use App\Policies\LeadPolicy;
use App\Support\PhoneNormalizer;

/**
 * Resolves an inbound caller phone number to an existing CRM Customer and Lead
 * strictly within the routed employee's permitted branch and authorization scope.
 *
 * Never fabricates customer records and refuses to pick arbitrarily when multiple
 * branch customers share the same phone number.
 */
class MatchInboundCustomer
{
    public function __construct(
        private readonly CustomerPolicy $customerPolicy,
        private readonly LeadPolicy $leadPolicy,
    ) {}

    /**
     * @return array{customer_id: int|null, lead_id: int|null}
     */
    public function matchForEmployee(User $employee, string $callerPhoneE164): array
    {
        $normalized = PhoneNormalizer::normalize($callerPhoneE164);
        if ($normalized === null || $employee->branch_id === null) {
            return ['customer_id' => null, 'lead_id' => null];
        }

        return BranchScope::withoutBranchScope(function () use ($employee, $normalized): array {
            $matches = Customer::query()
                ->where('branch_id', $employee->branch_id)
                ->where('phone', $normalized)
                ->limit(2)
                ->get();

            // Ambiguous or non-existent customer match -> keep customer_id null
            if ($matches->count() !== 1) {
                return ['customer_id' => null, 'lead_id' => null];
            }

            /** @var Customer $customer */
            $customer = $matches->first();

            if (! $this->customerPolicy->view($employee, $customer)) {
                return ['customer_id' => null, 'lead_id' => null];
            }

            $leads = Lead::query()
                ->where('branch_id', $employee->branch_id)
                ->where('customer_id', $customer->id)
                ->where('assigned_to', $employee->id)
                ->orderByDesc('id')
                ->limit(2)
                ->get();

            $leadId = null;
            if ($leads->count() === 1) {
                /** @var Lead $lead */
                $lead = $leads->first();
                if ($this->leadPolicy->view($employee, $lead)) {
                    $leadId = $lead->id;
                }
            }

            return [
                'customer_id' => $customer->id,
                'lead_id' => $leadId,
            ];
        });
    }
}
