<?php

namespace Database\Factories;

use App\Enums\FollowUpReason;
use App\Enums\FollowUpStatus;
use App\Models\Branch;
use App\Models\FollowUp;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<FollowUp>
 */
class FollowUpFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'branch_id' => Branch::factory(),
            'assigned_to' => User::factory(),
            'queue' => null,
            'lead_id' => null,
            'customer_id' => null,
            'callback_phone' => '+919000'.fake()->numerify('######'),
            'due_at' => now()->addHours(4),
            'status' => FollowUpStatus::Scheduled,
            'reason' => FollowUpReason::Scheduled,
            'notes' => fake()->sentence(),
            'completed_at' => null,
            'source_call_id' => null,
        ];
    }
}
