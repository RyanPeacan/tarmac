<?php

declare(strict_types=1);

use App\Actions\Cards\ArchiveCard;
use App\Actions\Cards\CreateCard;
use App\Actions\Cards\MoveCard;
use App\Actions\Cards\RestoreCard;
use App\Enums\CardPlace;
use App\Exceptions\InvalidPlaceException;
use App\Models\BoardList;
use App\Models\Card;
use App\Models\Project;
use App\Models\User;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->list = BoardList::factory()->create();
});

it('adds new cards at the bottom', function () {
    $titles = ['One', 'Two', 'Three'];

    foreach ($titles as $title) {
        app(CreateCard::class)->handle($this->user, $this->list, $title);
    }

    expect($this->list->cards()->ordered()->pluck('title')->all())->toBe($titles);
});

it('moves a card within its list', function (CardPlace $place, ?int $anchor, array $expected) {
    $cards = Card::factory()->count(4)->for($this->list, 'list')->create();

    app(MoveCard::class)->handle($this->user, $cards[2], $this->list, $place, $anchor === null ? null : $cards[$anchor]);

    expect(cardOrder($this->list))->toBe(array_map(fn (int $index): int => $cards[$index]->id, $expected));
})->with([
    'top' => [CardPlace::Top, null, [2, 0, 1, 3]],
    'bottom' => [CardPlace::Bottom, null, [0, 1, 3, 2]],
    'before the first' => [CardPlace::Before, 0, [2, 0, 1, 3]],
    'before' => [CardPlace::Before, 1, [0, 2, 1, 3]],
    'after' => [CardPlace::After, 0, [0, 2, 1, 3]],
    'after the last' => [CardPlace::After, 3, [0, 1, 3, 2]],
    'after the one above it' => [CardPlace::After, 1, [0, 1, 2, 3]],
]);

it('puts a card from another list at the bottom unless a place is given', function () {
    $cards = Card::factory()->count(2)->for($this->list, 'list')->create();
    [$first, $second] = Card::factory()->count(2)->create();

    app(MoveCard::class)->handle($this->user, $first, $this->list);
    app(MoveCard::class)->handle($this->user, $second, $this->list, CardPlace::After, $cards[0]);

    expect(cardOrder($this->list))->toBe([$cards[0]->id, $second->id, $cards[1]->id, $first->id]);
});

it('refuses a place next to a card that is not there', function () {
    [$card, $archived] = Card::factory()->count(2)->for($this->list, 'list')->create();
    $archived->forceFill(['archived_at' => now()])->save();
    $elsewhere = Card::factory()->create();

    foreach ([null, $card, $archived, $elsewhere] as $anchor) {
        expect(fn () => app(MoveCard::class)->handle($this->user, $card, $this->list, CardPlace::After, $anchor))
            ->toThrow(InvalidPlaceException::class);
    }
});

it('keeps every list in order through hundreds of moves', function () {
    mt_srand(42);

    $lists = BoardList::factory()->count(3)->create();
    $expected = $lists->mapWithKeys(fn (BoardList $list): array => [
        $list->id => Card::factory()->count(5)->for($list, 'list')->create()->modelKeys(),
    ])->all();

    // One card is archived, and still has to keep its place among the others.
    $hidden = $expected[$lists[0]->id][2];
    Card::whereKey($hidden)->update(['archived_at' => now()]);

    for ($i = 0; $i < 400; $i++) {
        $movable = array_values(array_diff(array_merge(...array_values($expected)), [$hidden]));
        $id = $movable[mt_rand(0, count($movable) - 1)];
        $list = $lists[mt_rand(0, 2)];

        $expected = array_map(fn (array $ids): array => array_values(array_diff($ids, [$id])), $expected);
        $anchors = array_values(array_diff($expected[$list->id], [$hidden]));
        $place = $anchors === [] ? CardPlace::Top : CardPlace::cases()[mt_rand(0, 3)];
        $anchor = in_array($place, [CardPlace::Before, CardPlace::After], true) ? $anchors[mt_rand(0, count($anchors) - 1)] : null;

        $index = match ($place) {
            CardPlace::Top => 0,
            CardPlace::Bottom => count($expected[$list->id]),
            CardPlace::Before => array_search($anchor, $expected[$list->id], true),
            CardPlace::After => array_search($anchor, $expected[$list->id], true) + 1,
        };
        array_splice($expected[$list->id], $index, 0, [$id]);

        app(MoveCard::class)->handle($this->user, Card::findOrFail($id), $list, $place, $anchor === null ? null : Card::findOrFail($anchor));
    }

    foreach ($lists as $list) {
        expect(cardOrder($list))->toBe($expected[$list->id]);
    }

    expect(tiedPositions())->toBe(0);
});

it('makes room when two cards have none between them', function () {
    [$first, $second, $third] = Card::factory()->count(3)->for($this->list, 'list')->create();

    for ($i = 0; $i < 25; $i++) {
        app(MoveCard::class)->handle($this->user, $third, $this->list, CardPlace::After, $first);
        [$second, $third] = [$third, $second];
    }

    expect(cardOrder($this->list))->toBe([$first->id, $second->id, $third->id])
        ->and(tiedPositions())->toBe(0);
});

it('brings a card back to the bottom of its list', function () {
    $cards = Card::factory()->count(3)->for($this->list, 'list')->create();

    app(ArchiveCard::class)->handle($this->user, $cards[0]);
    expect($this->list->cards()->onBoard()->ordered()->pluck('id')->all())->toBe([$cards[1]->id, $cards[2]->id]);

    app(RestoreCard::class)->handle($this->user, $cards[0]);
    expect($this->list->cards()->onBoard()->ordered()->pluck('id')->all())->toBe([$cards[1]->id, $cards[2]->id, $cards[0]->id]);
});

it('finds a card by its key', function (string $key, bool $found) {
    config(['tarmac.card_prefix' => 'ABC']);
    $card = Card::factory()->for(Project::factory())->create();

    expect(Card::whereCardKey(str_replace('ID', (string) $card->id, $key))->exists())->toBe($found)
        ->and($card->key)->toBe("ABC-{$card->id}");
})->with([
    ['ABC-ID', true],
    [' abc-ID ', true],
    ['TAR-ID', false],
    ['ABC-ID0', false],
    ['ABC-', false],
    ['ID', false],
    ['ABC-99999999999999999999999', false],
]);
