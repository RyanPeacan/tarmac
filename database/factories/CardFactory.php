<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Actions\Cards\CardPositions;
use App\Models\BoardList;
use App\Models\Card;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Card>
 */
class CardFactory extends Factory
{
    /**
     * Keeps cards in order when several are made before any is saved.
     */
    private static int $made = 0;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'list_id' => BoardList::factory(),
            'title' => fake()->sentence(4),
            'position' => fn (array $attributes): int => app(CardPositions::class)
                ->bottom(BoardList::query()->whereKey($attributes['list_id'])->sole()) + self::$made++,
        ];
    }

    public function archived(): static
    {
        return $this->state(['archived_at' => now()]);
    }
}
