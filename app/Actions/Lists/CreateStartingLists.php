<?php

declare(strict_types=1);

namespace App\Actions\Lists;

use App\Actions\Board\BoardTransaction;
use App\Enums\Color;
use App\Models\BoardList;

class CreateStartingLists
{
    public function __construct(private BoardTransaction $board) {}

    public function handle(): void
    {
        $this->board->run($this->createLists(...));
    }

    private function createLists(): void
    {
        if (BoardList::query()->exists()) {
            return;
        }

        $lists = [
            ['name' => 'Backlog', 'color' => Color::Gray],
            ['name' => 'To do', 'color' => Color::Blue],
            ['name' => 'In progress', 'color' => Color::Yellow],
            ['name' => 'Review', 'color' => Color::Purple],
            ['name' => 'Done', 'color' => Color::Green, 'is_finished' => true],
        ];

        foreach ($lists as $index => $list) {
            BoardList::create([...$list, 'position' => $index + 1]);
        }
    }
}
