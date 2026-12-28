<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\Color;
use App\Models\Agent;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Agent>
 */
class AgentFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->firstName(),
            'color' => fake()->randomElement(Color::cases()),
        ];
    }
}
