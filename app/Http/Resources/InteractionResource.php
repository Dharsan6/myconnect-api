<?php

namespace App\Http\Resources;

use App\Models\Interaction;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Interaction
 */
class InteractionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $this->loadMissing(['call:id,status,disposition', 'employee:id,name']);

        $payload = [
            'id' => (string) $this->id,
            'type' => $this->type->value,
            'occurred_at' => $this->occurred_at->utc()->format('Y-m-d\TH:i:s\Z'),
            'summary' => $this->summary,
        ];

        if ($this->call?->status !== null) {
            $payload['call_status'] = $this->call->status->value;
        }

        if ($this->call?->disposition !== null) {
            $payload['disposition'] = $this->call->disposition->value;
        }

        if ($this->employee?->name !== null) {
            $payload['employee_name'] = $this->employee->name;
        }

        return $payload;
    }
}
