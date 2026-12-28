<?php

declare(strict_types=1);

use App\Models\Activity;
use App\Models\BoardList;
use App\Models\Card;
use App\Models\User;
use Illuminate\Support\Facades\Concurrency;
use Illuminate\Support\Facades\DB;
use Tests\Concurrency\MoveRandomCards;

it('keeps a valid order when several people move cards at the same moment', function () {
    $user = User::factory()->create();
    [$first, $second] = BoardList::factory()->count(2)->create();
    $cardIds = Card::factory()->count(6)->for($first, 'list')->create()->modelKeys();
    $startAt = microtime(true) + 2;

    $results = collect(Concurrency::driver('process')->run(array_map(
        fn (int $seed): Closure => MoveRandomCards::job($seed, 40, $startAt, $user->id, [$first->id, $second->id], $cardIds),
        [1, 2, 3],
    )));

    expect($results->sum('moved'))->toBe(120)
        ->and($results->sum('ties'))->toBe(0)
        ->and($results->max('began'))->toBeLessThan($results->min('ended'))
        ->and(Activity::count())->toBe(120)
        ->and(tiedPositions())->toBe(0)
        ->and([...cardOrder($first), ...cardOrder($second)])->toEqualCanonicalizing($cardIds);
})->skip(fn (): bool => DB::getDatabaseName() === ':memory:', 'SQLite in memory belongs to one process.');
