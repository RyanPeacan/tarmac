<?php

declare(strict_types=1);

use App\Models\BoardList;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concurrency\MoveRandomCards;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(RefreshDatabase::class)->in('Feature');

pest()->extend(TestCase::class)->use(DatabaseTruncation::class)->afterEach(fn () => $this->truncateDatabaseTables())->in('Concurrency');

/**
 * @return list<int>
 */
function cardOrder(BoardList $list): array
{
    return $list->cards()->withTrashed()->ordered()->pluck('id')->all();
}

function tiedPositions(): int
{
    return MoveRandomCards::ties();
}
