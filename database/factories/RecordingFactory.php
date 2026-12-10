<?php

namespace Database\Factories;

use App\Enums\RecordingStatus;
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
            'provider_recording_id' => 'rec-'.Str::uuid(),
            'storage_key' => 'recordings/1/'.Str::uuid().'.mp3',
            'status' => RecordingStatus::Stored,
            'file_format' => 'mp3',
            'mime_type' => 'audio/mpeg',
            'size_bytes' => 1024,
            'duration' => fake()->numberBetween(15, 600),
            'stored_at' => now('UTC'),
            'created_at' => now('UTC'),
        ];
    }
}
