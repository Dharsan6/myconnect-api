<?php

namespace Database\Factories;

use App\Enums\Availability;
use App\Enums\Role;
use App\Models\Branch;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    protected static ?string $password;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'role' => Role::Employee,
            'branch_id' => Branch::factory(),
            'team_id' => null,
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'employee_code' => 'EMP'.fake()->unique()->numerify('####'),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'extension' => (string) fake()->unique()->numberBetween(1000, 9999),
            'registered_phone' => '+919000'.fake()->unique()->numerify('######'),
            'availability' => Availability::Unavailable,
            'remember_token' => Str::random(10),
        ];
    }

    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }

    public function unactivated(): static
    {
        return $this->state(fn (array $attributes) => [
            'password' => null,
            'email_verified_at' => null,
        ]);
    }

    public function superAdmin(): static
    {
        return $this->state(fn (array $attributes) => [
            'role' => Role::SuperAdmin,
            'branch_id' => null,
            'team_id' => null,
            'extension' => null,
        ]);
    }

    public function branchAdmin(): static
    {
        return $this->state(fn (array $attributes) => [
            'role' => Role::BranchAdmin,
            'team_id' => null,
        ]);
    }

    public function teamLeader(): static
    {
        return $this->state(fn (array $attributes) => [
            'role' => Role::TeamLeader,
        ]);
    }

    public function employee(): static
    {
        return $this->state(fn (array $attributes) => [
            'role' => Role::Employee,
        ]);
    }
}
