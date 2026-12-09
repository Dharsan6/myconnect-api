<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Call;
use App\Models\Recording;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Recording>
 */
class RecordingFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'branch_id' => Branch::factory(),
            'call_id' => Call::factory(),
            'storage_key' => 'recordings/'.Str::uuid().'.mp3',
            'duration' => fake()->numberBetween(15, 600),
            'created_at' => now(),
        ];
    }
}
