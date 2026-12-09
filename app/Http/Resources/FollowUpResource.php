<?php

namespace App\Http\Resources;

use App\Models\FollowUp;
use App\Support\PhoneMasker;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin FollowUp
 */
class FollowUpResource extends JsonResource
{
    /**
     * Transform the follow-up to match the OpenAPI FollowUp schema.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $this->loadMissing('customer:id,branch_id,name,phone');

        $rawPhone = $this->callback_phone ?? $this->customer?->phone;

        return [
            'id' => (string) $this->id,
            'status' => $this->effectiveStatus()->value,
            'due_at' => $this->due_at->utc()->format('Y-m-d\TH:i:s\Z'),
            'lead_id' => $this->lead_id !== null ? (string) $this->lead_id : null,
            'customer_id' => $this->customer_id !== null ? (string) $this->customer_id : null,
            'customer_name' => $this->customer?->name,
            'callback_phone_masked' => PhoneMasker::mask($rawPhone),
            'reason' => $this->reason->value,
            'notes' => $this->notes,
        ];
    }
}
