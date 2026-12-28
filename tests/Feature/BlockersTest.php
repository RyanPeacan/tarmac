<?php

declare(strict_types=1);

use App\Actions\Cards\AddBlocker;
use App\Actions\Cards\ArchiveCard;
use App\Actions\Cards\DeleteCard;
use App\Actions\Cards\DeleteCardForGood;
use App\Actions\Cards\MoveCard;
use App\Actions\Cards\RemoveBlocker;
use App\Actions\Lists\DeleteList;
use App\Actions\Lists\UpdateList;
use App\Actions\Projects\ArchiveProject;
use App\Enums\ActivityEvent;
use App\Enums\LandingReason;
use App\Events\CardLanded;
use App\Exceptions\CircularBlockerException;
use App\Models\Activity;
use App\Models\BoardList;
use App\Models\Card;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

beforeEach(function () {
    $this->user = User::factory()->admin()->create();
    $this->open = BoardList::factory()->create();
    $this->done = BoardList::factory()->finished()->create();
});

function block(Card $card, Card $blocker): void
{
    app(AddBlocker::class)->handle(User::query()->firstOrFail(), $card, $blocker);
}

/**
 * @return list<int>
 */
function unblockedCards(): array
{
    return Event::dispatched(CardLanded::class, fn (CardLanded $event): bool => $event->reason === LandingReason::Unblocked)
        ->map(fn (array $arguments): int => $arguments[0]->card->id)
        ->values()
        ->all();
}

it('refuses blockers that go in a circle', function () {
    [$a, $b, $c, $d, $other] = Card::factory()->count(5)->create();
    block($a, $b);
    block($a, $other);
    block($b, $c);
    block($c, $d);
    app(DeleteCard::class)->handle($this->user, $c);

    foreach ([[$a, $a, $a], [$b, $a, $a], [$d, $a, $c]] as [$card, $blocker, $inTheWay]) {
        expect(fn () => block($card, $blocker))
            ->toThrow(fn (CircularBlockerException $exception) => expect($exception->inTheWay->is($inTheWay))->toBeTrue());
    }

    block($a, $d);
    expect(DB::table('card_blockers')->count())->toBe(5);
});

it('adds and removes a blocker, recording each once', function () {
    [$card, $blocker] = Card::factory()->count(2)->create();

    block($card, $blocker);
    block($card, $blocker);
    expect($card->isBlocked())->toBeTrue()->and($blocker->isBlocked())->toBeFalse();

    app(RemoveBlocker::class)->handle($this->user, $card, $blocker);
    app(RemoveBlocker::class)->handle($this->user, $card, $blocker);
    expect($card->isBlocked())->toBeFalse()
        ->and(Activity::orderBy('id')->get()->map(fn (Activity $activity): array => [$activity->event, $activity->properties])->all())->toBe([
            [ActivityEvent::BlockerAdded, ['blocker' => $blocker->key]],
            [ActivityEvent::BlockerRemoved, ['blocker' => $blocker->key]],
        ]);
});

it('announces a card once when its last blocker is finished', function (Closure $finish) {
    Event::fake([CardLanded::class]);
    $project = Project::factory()->create();
    [$first, $last] = Card::factory()->count(2)->for($this->open, 'list')->for($project)->create();
    $card = Card::factory()->create();
    block($card, $first);
    block($card, $last);

    app(MoveCard::class)->handle($this->user, $first, $this->done);
    expect(unblockedCards())->toBe([])->and($card->isBlocked())->toBeTrue();

    $finish($this->user, $last, $this->done, $card);
    expect(unblockedCards())->toBe([$card->id])
        ->and($card->isBlocked())->toBeFalse()
        ->and(Card::unblocked()->whereKey($card)->exists())->toBeTrue();
})->with([
    'moved to a finished list' => fn (User $user, Card $last, BoardList $done) => app(MoveCard::class)->handle($user, $last, $done),
    'archived' => fn (User $user, Card $last) => app(ArchiveCard::class)->handle($user, $last),
    'deleted' => fn (User $user, Card $last) => app(DeleteCard::class)->handle($user, $last),
    'its project archived' => fn (User $user, Card $last) => app(ArchiveProject::class)->handle($user, $last->project),
    'its list marked as finished' => fn (User $user, Card $last) => app(UpdateList::class)->handle($user, $last->list, $last->list->name, $last->list->color, true),
    'its list deleted' => fn (User $user, Card $last, BoardList $done) => app(DeleteList::class)->handle($user, $last->list, $done),
    'removed as a blocker' => fn (User $user, Card $last, BoardList $done, Card $card) => app(RemoveBlocker::class)->handle($user, $card, $last),
]);

it('announces a card once when both blockers are finished together', function () {
    Event::fake([CardLanded::class]);
    $card = Card::factory()->create();
    Card::factory()->count(2)->for($this->open, 'list')->create()->each(fn (Card $blocker) => block($card, $blocker));

    app(DeleteList::class)->handle($this->user, $this->open, $this->done);

    expect(unblockedCards())->toBe([$card->id]);
});

it('does not announce a card again when a finished blocker changes', function () {
    Event::fake([CardLanded::class]);
    [$card, $blocker] = Card::factory()->count(2)->create();
    block($card, $blocker);
    app(MoveCard::class)->handle($this->user, $blocker, $this->done);

    app(ArchiveCard::class)->handle($this->user, $blocker);
    app(DeleteCard::class)->handle($this->user, $blocker);
    app(DeleteCardForGood::class)->handle($this->user, $blocker);

    expect(unblockedCards())->toBe([$card->id]);
});

it('does not announce cards that are off the board, or finished along with their blocker', function () {
    Event::fake([CardLanded::class]);
    $blocker = Card::factory()->for($this->open, 'list')->create();
    $archived = Card::factory()->create();
    $together = Card::factory()->for($this->open, 'list')->create();
    block($archived, $blocker);
    block($together, $blocker);
    app(ArchiveCard::class)->handle($this->user, $archived);

    app(DeleteList::class)->handle($this->user, $this->open, $this->done);

    expect(unblockedCards())->toBe([]);
});

it('announces nothing when a finished blocker is removed', function () {
    Event::fake([CardLanded::class]);
    $card = Card::factory()->create();
    $finished = Card::factory()->for($this->done, 'list')->create();
    block($card, $finished);
    expect($card->isBlocked())->toBeFalse();

    app(RemoveBlocker::class)->handle($this->user, $card, $finished);

    expect(unblockedCards())->toBe([]);
});

it('announces an unblocked card only after the change is saved', function () {
    [$card, $blocker] = Card::factory()->count(2)->create();
    block($card, $blocker);
    $landed = 0;
    Event::listen(function (CardLanded $event) use (&$landed): void {
        $landed++;
    });

    DB::transaction(function () use ($blocker, &$landed): void {
        app(ArchiveCard::class)->handle($this->user, $blocker);
        expect($landed)->toBe(0);
    });

    expect($landed)->toBe(1);
});
