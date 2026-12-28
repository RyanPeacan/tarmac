<?php

declare(strict_types=1);

use App\Actions\Users\SetProjectLimits;
use App\Models\BoardList;
use App\Models\Project;
use App\Models\User;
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

function limitedTo(Project ...$projects): User
{
    $user = User::factory()->create();
    app(SetProjectLimits::class)->handle(User::factory()->admin()->create(), $user, array_column($projects, 'id'));

    return $user->fresh();
}
