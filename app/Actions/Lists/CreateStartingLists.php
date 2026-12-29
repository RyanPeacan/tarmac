<?php

declare(strict_types=1);

namespace App\Actions\Lists;

use App\Actions\Board\BoardTransaction;
use App\Enums\StartingLists;
use App\Models\BoardList;

class CreateStartingLists
{
    public function __construct(private BoardTransaction $board) {}

    public function handle(StartingLists $set = StartingLists::General): void
    {
        $this->board->run(fn () => $this->createLists($set));
    }

    private function createLists(StartingLists $set): void
    {
        if (BoardList::query()->exists()) {
            return;
        }

        foreach ($set->lists() as $index => $list) {
            BoardList::create([...$list, 'position' => $index + 1]);
        }
    }
}
