<?php

declare(strict_types=1);

use App\Enums\ActivityEvent;
use App\Models\Activity;
use App\Models\Agent;
use App\Models\BoardList;
use App\Models\Card;
use Illuminate\Support\Facades\Concurrency;
use Illuminate\Support\Facades\DB;
use Tests\Concurrency\CallTools;

it('gives a different next card to everyone who asks at the same moment', function () {
    $list = BoardList::factory()->create(['name' => 'Ready']);
    $cards = Card::factory()->count(30)->for($list, 'list')->create();
    [, $secret] = makeToken([Agent::factory()->create()]);
    $calls = array_fill(0, 10, ['list' => 'Ready', 'claim' => true]);
    $startAt = microtime(true) + 2;

    $keys = Concurrency::driver('process')->run(array_fill(0, 3, CallTools::job($startAt, $secret, 'next_card', $calls)));

    expect(array_merge(...$keys))->toEqualCanonicalizing($cards->pluck('key')->all())
        ->and(Activity::query()->where('event', ActivityEvent::CardClaimed)->count())->toBe(30);
})->skip(fn (): bool => DB::getDatabaseName() === ':memory:', 'SQLite in memory belongs to one process.');

it('creates one card when the same request arrives several times at the same moment', function () {
    BoardList::factory()->create(['name' => 'Ready']);
    [, $secret] = makeToken([Agent::factory()->create()]);
    $calls = array_map(fn (int $number): array => ['title' => "Card {$number}", 'list' => 'Ready', 'request_id' => "request-{$number}"], range(1, 10));
    $startAt = microtime(true) + 2;

    [$first, $second, $third] = Concurrency::driver('process')->run(array_fill(0, 3, CallTools::job($startAt, $secret, 'create_card', $calls)));

    expect($first)->toBe($second)->toBe($third)->not->toContain(null)
        ->and(Card::count())->toBe(10);
})->skip(fn (): bool => DB::getDatabaseName() === ':memory:', 'SQLite in memory belongs to one process.');

it('adds one comment when the same request arrives several times at the same moment', function () {
    $card = Card::factory()->create();
    [, $secret] = makeToken([Agent::factory()->create()]);
    $calls = array_map(fn (int $number): array => ['card' => $card->key, 'text' => "Comment {$number}", 'request_id' => "request-{$number}"], range(1, 10));
    $startAt = microtime(true) + 2;

    $keys = Concurrency::driver('process')->run(array_fill(0, 3, CallTools::job($startAt, $secret, 'add_comment', $calls)));

    expect(array_merge(...$keys))->toBe(array_fill(0, 30, $card->key))
        ->and($card->comments()->count())->toBe(10);
})->skip(fn (): bool => DB::getDatabaseName() === ':memory:', 'SQLite in memory belongs to one process.');
