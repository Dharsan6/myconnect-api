<?php

namespace App\Http\Resources;

use App\Models\Call;
use App\Support\PhoneMasker;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Call
 */
class CallResource extends JsonResource
{
    /**
     * Transform the call record to match the OpenAPI Call schema.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $this->loadMissing('customer:id,branch_id,name,phone');

        $rawPhone = $this->counterparty_phone ?? $this->customer?->phone;

        return [
            'id' => (string) $this->id,
            'direction' => $this->direction->value,
            'status' => $this->status->value,
            'lead_id' => $this->lead_id !== null ? (string) $this->lead_id : null,
            'customer_id' => $this->customer_id !== null ? (string) $this->customer_id : null,
            'customer_name' => $this->customer?->name,
            'counterparty_phone_masked' => PhoneMasker::mask($rawPhone),
            'started_at' => $this->started_at?->utc()->format('Y-m-d\TH:i:s\Z'),
            'answered_at' => $this->answered_at?->utc()->format('Y-m-d\TH:i:s\Z'),
            'ended_at' => $this->ended_at?->utc()->format('Y-m-d\TH:i:s\Z'),
            'duration_seconds' => $this->duration_seconds,
            'disposition_required' => (bool) ($this->disposition_required && $this->disposition_saved_at === null),
            'disposition' => $this->disposition?->value,
            'notes' => $this->notes,
        ];
    }
}
