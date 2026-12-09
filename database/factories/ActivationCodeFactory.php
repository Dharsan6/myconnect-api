<?php

namespace Database\Factories;

use App\Models\ActivationCode;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<ActivationCode>
 */
class ActivationCodeFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'code_hash' => Hash::make(Str::upper(Str::random(8))),
            'expires_at' => now()->addHours(72),
            'used_at' => null,
        ];
    }
}
