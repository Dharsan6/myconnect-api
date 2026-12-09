<?php

namespace Database\Factories;

use App\Models\WebhookEvent;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<WebhookEvent>
 */
class WebhookEventFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'provider' => 'plivo',
            'unique_key' => 'plivo:'.Str::uuid(),
            'payload' => ['Event' => 'StartApp', 'CallStatus' => 'ringing'],
            'processed_at' => null,
        ];
    }
}
