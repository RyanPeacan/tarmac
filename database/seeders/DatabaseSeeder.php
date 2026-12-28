<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Actions\Lists\CreateStartingLists;
use App\Enums\Color;
use App\Models\BoardList;
use App\Models\Card;
use App\Models\Project;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Demo data for local use.
 */
class DatabaseSeeder extends Seeder
{
    public function run(CreateStartingLists $createStartingLists): void
    {
        if (! app()->isLocal()) {
            throw new RuntimeException('Demo data is for local use only. Set APP_ENV to "local" to use it.');
        }

        if (Card::withTrashed()->exists()) {
            throw new RuntimeException('This board already has cards.');
        }

        DB::transaction(function () use ($createStartingLists): void {
            $createStartingLists->handle();
            $this->createCards();
        });
    }

    private function createCards(): void
    {
        $website = Project::factory()->create(['name' => 'Example website', 'color' => Color::Blue, 'repo' => 'github.com/example/website']);
        $app = Project::factory()->create(['name' => 'Example app', 'color' => Color::Orange, 'repo' => 'github.com/example/app']);

        $titles = [
            ['Compare two search services', $website],
            ['Write the accessibility statement', $website],
            ['Order new stickers', null],
            ['Show an error when the form fails to send', $website],
            ['Let people export their data', $app],
            ['Speed up the start screen', $app],
            ['Replace the old logo', $website],
            ['Fix the time zone on reminders', $app],
        ];

        $lists = BoardList::query()->ordered()->get();

        foreach ($titles as $index => [$title, $project]) {
            Card::factory()->for($lists[$index % $lists->count()], 'list')->create([
                'title' => $title,
                'description' => "What we want:\n\n- A short description\n- A clear result",
                'project_id' => $project?->id,
            ]);
        }
    }
}
