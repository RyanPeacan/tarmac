<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\Color;
use App\Models\BoardList;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BoardList>
 */
class BoardListFactory extends Factory
{
    /**
     * Keeps lists in order when several are made before any is saved.
     */
    private static int $made = 0;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->word(),
            'color' => fake()->randomElement(Color::cases()),
            'position' => fn (): int => (int) BoardList::query()->max('position') + 1 + self::$made++,
        ];
    }

    public function finished(): static
    {
        return $this->state(['is_finished' => true]);
    }
}
