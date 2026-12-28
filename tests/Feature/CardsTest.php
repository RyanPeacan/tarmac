<?php

declare(strict_types=1);

use App\Actions\Cards\ArchiveCard;
use App\Actions\Cards\CreateCard;
use App\Actions\Cards\DeleteCard;
use App\Actions\Cards\DeleteCardForGood;
use App\Actions\Cards\MoveCard;
use App\Actions\Cards\RestoreCard;
use App\Actions\Cards\UpdateCard;
use App\Enums\ActivityEvent;
use App\Enums\CardPlace;
use App\Enums\LandingReason;
use App\Events\CardFinished;
use App\Events\CardLanded;
use App\Exceptions\StaleCardException;
use App\Models\Activity;
use App\Models\BoardList;
use App\Models\Card;
use App\Models\Project;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

beforeEach(function () {
    $this->user = User::factory()->create();
});

it('refuses an edit based on an old version and hands back the current text', function () {
    $card = Card::factory()->create(['title' => 'Old', 'description' => 'Old text']);

    app(UpdateCard::class)->handle($this->user, $card, 1, 'New', 'New text', null);

    expect(fn () => app(UpdateCard::class)->handle($this->user, $card, 1, 'Mine', 'My text', null))
        ->toThrow(function (StaleCardException $exception) {
            expect($exception->current)->title->toBe('New')->description->toBe('New text')->version->toBe(2);
        });

    expect($card->fresh())->title->toBe('New')->version->toBe(2)
        ->and(Activity::count())->toBe(1);
});

it('does not make an open edit out of date by moving the card', function () {
    $card = Card::factory()->create();

    app(MoveCard::class)->handle($this->user, $card, BoardList::factory()->create());
    app(UpdateCard::class)->handle($this->user, $card, 1, 'New', null, null);

    expect($card->fresh()->title)->toBe('New');
});

it('records nothing when an edit changes nothing', function () {
    $card = Card::factory()->create();

    app(UpdateCard::class)->handle($this->user, $card, 1, $card->title, $card->description, null);

    expect(Activity::count())->toBe(0)->and($card->fresh()->version)->toBe(1);
});

it('records each change to a card once', function (Closure $change, ActivityEvent $event, ?array $properties) {
    $from = BoardList::factory()->create(['name' => 'From']);
    $to = BoardList::factory()->create(['name' => 'To']);
    $card = Card::factory()->for($from, 'list')->create();

    $change($this->user, $card, $to);

    expect(Activity::sole())
        ->event->toBe($event)
        ->actor_id->toBe($this->user->id)
        ->subject_type->toBe('card')
        ->subject_name->toStartWith('TAR-')
        ->properties->toEqual($properties);
})->with([
    'create' => [fn (User $user, Card $card, BoardList $to) => app(CreateCard::class)->handle($user, $to, 'New'), ActivityEvent::CardCreated, ['list' => 'To']],
    'edit' => [fn (User $user, Card $card) => app(UpdateCard::class)->handle($user, $card, 1, 'New', 'Text', Project::factory()->create()), ActivityEvent::CardEdited, ['changed' => 'project, title, description']],
    'move' => [fn (User $user, Card $card, BoardList $to) => app(MoveCard::class)->handle($user, $card, $to), ActivityEvent::CardMoved, ['from' => 'From', 'to' => 'To']],
    'reorder' => [fn (User $user, Card $card) => app(MoveCard::class)->handle($user, $card, $card->list, CardPlace::Top), ActivityEvent::CardReordered, ['list' => 'From']],
    'archive' => [fn (User $user, Card $card) => app(ArchiveCard::class)->handle($user, $card), ActivityEvent::CardArchived, null],
    'delete' => [fn (User $user, Card $card) => app(DeleteCard::class)->handle($user, $card), ActivityEvent::CardDeleted, null],
    'restore' => [function (User $user, Card $card) {
        $card->delete();
        app(RestoreCard::class)->handle($user, $card);
    }, ActivityEvent::CardRestored, ['list' => 'From']],
    'delete for good' => [function (User $user, Card $card) {
        $card->delete();
        $user->forceFill(['role' => 'admin']);
        app(DeleteCardForGood::class)->handle($user, $card);
    }, ActivityEvent::CardDeletedForGood, null],
]);

it('lets only admins delete a card for good, and only from the trash', function () {
    $admin = User::factory()->admin()->create();
    $card = Card::factory()->create();

    expect(fn () => app(DeleteCardForGood::class)->handle($admin, $card))->toThrow(AuthorizationException::class);
    app(DeleteCard::class)->handle($this->user, $card);
    expect(fn () => app(DeleteCardForGood::class)->handle($this->user, $card))->toThrow(AuthorizationException::class);

    app(DeleteCardForGood::class)->handle($admin, $card);
    expect(Card::withTrashed()->count())->toBe(0);
});

it('changes archived and deleted cards only by restoring them', function (string $column) {
    $card = Card::factory()->create([$column => now()]);

    expect(fn () => app(UpdateCard::class)->handle($this->user, $card, 1, 'New', null, null))->toThrow(AuthorizationException::class)
        ->and(fn () => app(MoveCard::class)->handle($this->user, $card, BoardList::factory()->create()))->toThrow(AuthorizationException::class)
        ->and(fn () => app(ArchiveCard::class)->handle($this->user, $card))->toThrow(AuthorizationException::class);

    app(RestoreCard::class)->handle($this->user, $card);

    expect(Card::onBoard()->count())->toBe(1)
        ->and(fn () => app(RestoreCard::class)->handle($this->user, $card))->toThrow(AuthorizationException::class);
})->with(['archived_at', 'deleted_at']);

it('announces where a card lands and when it is finished', function () {
    Event::fake([CardLanded::class, CardFinished::class]);
    $open = BoardList::factory()->create();
    $done = BoardList::factory()->finished()->create();

    $card = app(CreateCard::class)->handle($this->user, $open, 'New');
    app(MoveCard::class)->handle($this->user, $card, $open, CardPlace::Top);
    Event::assertDispatchedTimes(CardLanded::class, 1);
    Event::assertNotDispatched(CardFinished::class);

    app(MoveCard::class)->handle($this->user, $card, $done);
    Event::assertDispatched(fn (CardLanded $event): bool => $event->reason === LandingReason::Moved && $event->list->is($done));
    Event::assertDispatchedTimes(CardFinished::class, 1);

    app(MoveCard::class)->handle($this->user, $card, BoardList::factory()->finished()->create());
    app(ArchiveCard::class)->handle($this->user, $card);
    app(DeleteCard::class)->handle($this->user, $card);
    Event::assertDispatchedTimes(CardFinished::class, 1);

    app(RestoreCard::class)->handle($this->user, $card);
    Event::assertDispatched(fn (CardLanded $event): bool => $event->reason === LandingReason::Restored);
    Event::assertDispatchedTimes(CardLanded::class, 4);
});

it('counts archiving or deleting an open card as finishing it', function (string $action) {
    Event::fake([CardFinished::class]);

    app($action)->handle($this->user, Card::factory()->create());

    Event::assertDispatchedTimes(CardFinished::class, 1);
})->with([ArchiveCard::class, DeleteCard::class]);

it('announces nothing until the change is saved', function () {
    $list = BoardList::factory()->create();
    $landed = 0;
    $finished = 0;
    Event::listen(function (CardLanded $event) use (&$landed): void {
        $landed++;
    });
    Event::listen(function (CardFinished $event) use (&$finished): void {
        $finished++;
    });

    $change = function () use ($list): void {
        app(ArchiveCard::class)->handle($this->user, app(CreateCard::class)->handle($this->user, $list, 'New'));
    };

    DB::transaction(function () use ($change, &$landed, &$finished): void {
        $change();
        expect([$landed, $finished])->toBe([0, 0]);
    });
    expect([$landed, $finished])->toBe([1, 1]);

    try {
        DB::transaction(function () use ($change): void {
            $change();
            throw new RuntimeException;
        });
    } catch (RuntimeException) {
    }

    expect([$landed, $finished])->toBe([1, 1])->and(Card::count())->toBe(1);
});

it('keeps passwords out of queued events', function (string $event) {
    $card = Card::factory()->create();
    $arguments = $event === CardLanded::class ? [$card, $card->list, LandingReason::Created, $this->user] : [$card, $this->user];

    expect(serialize(new $event(...$arguments)))->not->toContain($this->user->password);
})->with([CardLanded::class, CardFinished::class]);
