<?php

namespace App\Http\Resources;

use App\Models\Lead;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Lead
 */
class LeadDetailResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $this->loadMissing('customer');

        return [
            ...LeadResource::make($this->resource)->toArray($request),
            'source' => $this->source,
            'notes' => $this->notes,
            'customer' => $this->customer
                ? CustomerResource::make($this->customer)->toArray($request)
                : null,
        ];
    }
}
