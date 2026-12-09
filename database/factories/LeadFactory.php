<?php

namespace Database\Factories;

use App\Enums\LeadStatus;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Lead;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Lead>
 */
class LeadFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'branch_id' => Branch::factory(),
            'customer_id' => Customer::factory(),
            'assigned_to' => User::factory(),
            'status' => fake()->randomElement(LeadStatus::cases()),
            'next_action' => fake()->randomElement([
                'Initial discovery call',
                'Send pricing proposal',
                'Follow up on demo feedback',
                'Confirm onboarding date',
            ]),
            'next_action_at' => now()->addHours(fake()->numberBetween(1, 72)),
            'source' => fake()->randomElement(['website', 'referral', 'campaign', 'walk_in']),
            'notes' => fake()->sentence(),
            'last_contacted_at' => fake()->boolean(60) ? now()->subHours(fake()->numberBetween(1, 96)) : null,
        ];
    }
}
