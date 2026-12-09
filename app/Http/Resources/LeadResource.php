<?php

namespace App\Http\Resources;

use App\Models\Lead;
use App\Support\PhoneMasker;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Lead
 */
class LeadResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $this->loadMissing('customer:id,branch_id,name,phone');

        return [
            'id' => (string) $this->id,
            'customer_id' => (string) $this->customer_id,
            'customer_name' => $this->customer?->name ?? '',
            'phone_masked' => PhoneMasker::mask($this->customer?->phone) ?? '',
            'status' => $this->status->value,
            'next_action' => $this->next_action,
            'next_action_at' => $this->next_action_at?->utc()->format('Y-m-d\TH:i:s\Z'),
            'last_contacted_at' => $this->last_contacted_at?->utc()->format('Y-m-d\TH:i:s\Z'),
        ];
    }
}
