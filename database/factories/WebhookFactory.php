<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Webhook;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Webhook>
 */
class WebhookFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->words(2, true),
            'address' => 'https://agents.example.com/hooks/builder',
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(fn (Webhook $webhook) => $webhook->replaceSecret());
    }
}
