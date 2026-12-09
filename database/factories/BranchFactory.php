<?php

namespace Database\Factories;

use App\Models\Branch;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Branch>
 */
class BranchFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $city = fake()->randomElement(['Bengaluru', 'Mumbai', 'Pune', 'Chennai', 'Hyderabad']);

        return [
            'name' => $city.' Branch '.fake()->unique()->numerify('##'),
            'code' => Str::upper(Str::substr($city, 0, 3)).fake()->unique()->numerify('##'),
            'city' => $city,
            'timezone' => 'Asia/Kolkata',
            'is_active' => true,
        ];
    }
}
