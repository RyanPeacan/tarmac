<?php

declare(strict_types=1);

use App\Enums\ActivityEvent;
use App\Models\Activity;
use App\Models\Agent;
use App\Models\Card;
use Illuminate\Support\Facades\Concurrency;
use Illuminate\Support\Facades\DB;
use Tests\Concurrency\ClaimCards;

it('gives a card to one winner when it is claimed several times at the same moment', function (int $agents) {
    $agentIds = Agent::factory()->count($agents)->create()->modelKeys();
    $cardIds = Card::factory()->count(20)->create()->modelKeys();
    $startAt = microtime(true) + 2;

    $won = Concurrency::driver('process')->run(array_map(
        fn (int $process): Closure => ClaimCards::job($startAt, $agentIds[$process % $agents], $cardIds),
        [0, 1, 2],
    ));

    expect(array_merge(...$won))->toEqualCanonicalizing($cardIds)
        ->and(Activity::query()->where('event', ActivityEvent::CardClaimed)->count())->toBe(20)
        ->and(Card::whereNull('claimed_by')->count())->toBe(0);
})->with([
    'one agent' => 1,
    'three agents' => 3,
])->skip(fn (): bool => DB::getDatabaseName() === ':memory:', 'SQLite in memory belongs to one process.');
