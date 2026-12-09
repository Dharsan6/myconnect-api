<?php

namespace Database\Factories;

use App\Enums\InteractionType;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Interaction;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Interaction>
 */
class InteractionFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'branch_id' => Branch::factory(),
            'customer_id' => Customer::factory(),
            'type' => InteractionType::Note,
            'call_id' => null,
            'follow_up_id' => null,
            'employee_id' => User::factory(),
            'summary' => fake()->sentence(),
            'occurred_at' => now(),
        ];
    }
}
