<?php

namespace Database\Factories;

use App\Enums\CallDirection;
use App\Enums\CallStatus;
use App\Models\Branch;
use App\Models\Call;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Call>
 */
class CallFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'branch_id' => Branch::factory(),
            'employee_id' => User::factory(),
            'lead_id' => null,
            'customer_id' => null,
            'follow_up_id' => null,
            'direction' => CallDirection::Outbound,
            'status' => CallStatus::Reserved,
            'client_request_id' => (string) Str::uuid(),
            'employee_leg_uuid' => null,
            'customer_leg_uuid' => null,
            'counterparty_phone' => '+919000'.fake()->numerify('######'),
            'started_at' => now(),
            'answered_at' => null,
            'ended_at' => null,
            'duration_seconds' => null,
            'disposition_required' => false,
            'disposition' => null,
            'notes' => null,
            'disposition_saved_at' => null,
        ];
    }
}
