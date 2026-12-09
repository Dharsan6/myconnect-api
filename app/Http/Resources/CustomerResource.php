<?php

namespace App\Http\Resources;

use App\Models\Customer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Customer
 */
class CustomerResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $payload = [
            'id' => (string) $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'city' => $this->city,
            'tags' => array_values($this->tags ?? []),
        ];

        if ($request->user()?->can('viewPhone', $this->resource)) {
            $payload['phone'] = $this->phone;
        }

        return $payload;
    }
}
