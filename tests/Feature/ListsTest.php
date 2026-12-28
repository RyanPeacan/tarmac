<?php

declare(strict_types=1);

use App\Actions\Lists\CreateList;
use App\Actions\Lists\DeleteList;
use App\Actions\Lists\ReorderLists;
use App\Actions\Lists\UpdateList;
use App\Enums\ActivityEvent;
use App\Enums\Color;
use App\Events\CardFinished;
use App\Events\CardLanded;
use App\Exceptions\ListNotEmptyException;
use App\Exceptions\ListsChangedException;
use App\Models\Activity;
use App\Models\BoardList;
use App\Models\Card;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Event;

beforeEach(function () {
    $this->admin = User::factory()->admin()->create();
});

it('adds a list at the end', function () {
    BoardList::factory()->count(2)->create();

    $list = app(CreateList::class)->handle($this->admin, 'Waiting', Color::Teal);

    expect(BoardList::ordered()->get()->last()->is($list))->toBeTrue()
        ->and(Activity::sole())->event->toBe(ActivityEvent::ListCreated)->subject_name->toBe('Waiting');
});

it('edits a list, and finishes its cards when it becomes a finished list', function () {
    Event::fake([CardFinished::class]);
    $list = BoardList::factory()->create(['name' => 'Old', 'color' => Color::Red]);
    Card::factory()->count(2)->for($list, 'list')->create();
    Card::factory()->archived()->for($list, 'list')->create();

    app(UpdateList::class)->handle($this->admin, $list, 'New', Color::Red, true);
    app(UpdateList::class)->handle($this->admin, $list, 'New', Color::Red, true);

    expect($list->fresh())->name->toBe('New')->is_finished->toBeTrue()
        ->and(Activity::sole())->event->toBe(ActivityEvent::ListEdited)
        ->properties->toBe(['changed' => 'name, is_finished', 'previous_name' => 'Old']);
    Event::assertDispatchedTimes(CardFinished::class, 2);
});

it('reorders the lists', function () {
    [$a, $b, $c] = BoardList::factory()->count(3)->create()->modelKeys();

    app(ReorderLists::class)->handle($this->admin, [$c, $a, $b]);

    expect(BoardList::ordered()->pluck('id')->all())->toBe([$c, $a, $b])
        ->and(Activity::sole()->event)->toBe(ActivityEvent::ListsReordered);

    foreach ([[$a, $b], [$a, $b, $b], [$a, $b, $c, $c], [$a, $b, 999]] as $ids) {
        expect(fn () => app(ReorderLists::class)->handle($this->admin, $ids))->toThrow(ListsChangedException::class);
    }
});

it('needs somewhere else for the cards of a deleted list', function (array $state) {
    $list = BoardList::factory()->create();
    Card::factory()->for($list, 'list')->create($state);

    foreach ([null, $list] as $destination) {
        expect(fn () => app(DeleteList::class)->handle($this->admin, $list, $destination))->toThrow(ListNotEmptyException::class);
    }

    expect($list->fresh())->not->toBeNull()->and(Activity::count())->toBe(0);
})->with([
    'on the board' => [[]],
    'archived' => [fn () => ['archived_at' => now()]],
    'in the trash' => [fn () => ['deleted_at' => now()]],
]);

it('moves the cards of a deleted list below the ones already there', function () {
    Event::fake([CardLanded::class, CardFinished::class]);
    $list = BoardList::factory()->create();
    $done = BoardList::factory()->finished()->create(['name' => 'Done']);
    $moving = Card::factory()->count(3)->for($list, 'list')->create();
    $moving[1]->delete();
    $there = Card::factory()->count(4)->for($done, 'list')->create();

    app(DeleteList::class)->handle($this->admin, $list, $done);

    expect(BoardList::sole()->is($done))->toBeTrue()
        ->and(cardOrder($done))->toBe([...$there->modelKeys(), ...$moving->modelKeys()])
        ->and(tiedPositions())->toBe(0)
        ->and($moving[1]->fresh()->trashed())->toBeTrue()
        ->and(Activity::sole())->event->toBe(ActivityEvent::ListDeleted)
        ->properties->toBe(['cards' => 3, 'moved_to' => 'Done']);
    Event::assertDispatchedTimes(CardLanded::class, 2);
    Event::assertDispatchedTimes(CardFinished::class, 2);
});

it('deletes an empty list', function () {
    app(DeleteList::class)->handle($this->admin, BoardList::factory()->create());

    expect(BoardList::count())->toBe(0)->and(Activity::count())->toBe(1);
});

it('lets only admins change lists', function () {
    $member = User::factory()->create();
    $list = BoardList::factory()->create();

    $changes = [
        fn () => app(CreateList::class)->handle($member, 'New', Color::Red),
        fn () => app(UpdateList::class)->handle($member, $list, 'New', Color::Red, true),
        fn () => app(ReorderLists::class)->handle($member, [$list->id]),
        fn () => app(DeleteList::class)->handle($member, $list),
    ];

    foreach ($changes as $change) {
        expect($change)->toThrow(AuthorizationException::class);
    }

    expect($member->can('view', $list))->toBeTrue()->and(Activity::count())->toBe(0);
});
