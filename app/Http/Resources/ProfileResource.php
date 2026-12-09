<?php

namespace App\Http\Resources;

use App\Enums\Availability;
use App\Enums\CallStatus;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin User
 */
class ProfileResource extends JsonResource
{
    /**
     * Transform the employee profile to match the OpenAPI Profile schema.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $this->loadMissing(['branch', 'team']);

        $pendingCallId = $this->calls()
            ->where('disposition_required', true)
            ->whereNull('disposition_saved_at')
            ->latest('id')
            ->value('id');

        $hasActiveCall = $this->calls()
            ->whereIn('status', [
                CallStatus::Reserved->value,
                CallStatus::Connecting->value,
                CallStatus::Answered->value,
            ])
            ->exists();

        $storedAvailability = $this->availability === Availability::OnACall
            ? Availability::Unavailable
            : ($this->availability ?? Availability::Unavailable);

        $effectiveAvailability = $hasActiveCall
            ? Availability::OnACall->value
            : $storedAvailability->value;

        $payload = [
            'id' => (string) $this->id,
            'name' => $this->name,
            'role' => $this->role->value,
            'branch' => $this->branch ? [
                'id' => (string) $this->branch->id,
                'name' => $this->branch->name,
            ] : [
                'id' => '0',
                'name' => 'Organization',
            ],
            'team' => $this->team ? [
                'id' => (string) $this->team->id,
                'name' => $this->team->name,
            ] : null,
            'extension' => (string) ($this->extension ?? ''),
            'availability' => $effectiveAvailability,
            'pending_call_id' => $pendingCallId !== null ? (string) $pendingCallId : null,
        ];

        if ($this->registered_phone !== null) {
            $payload['registered_phone'] = $this->registered_phone;
        }

        return $payload;
    }
}
