<?php

declare(strict_types=1);

use App\Access\ProjectAccess;
use App\Actions\Cards\AddBlocker;
use App\Actions\Cards\AddChecklistItem;
use App\Actions\Cards\AddComment;
use App\Actions\Cards\AddLink;
use App\Actions\Cards\ArchiveCard;
use App\Actions\Cards\ClaimCard;
use App\Actions\Cards\DeleteCard;
use App\Actions\Cards\MoveCard;
use App\Actions\Cards\ReleaseCard;
use App\Actions\Cards\RemoveBlocker;
use App\Actions\Cards\RemoveChecklistItem;
use App\Actions\Cards\RemoveLink;
use App\Actions\Cards\RestoreCard;
use App\Actions\Cards\SetCardLabels;
use App\Actions\Cards\SetPullRequestState;
use App\Actions\Cards\UpdateCard;
use App\Actions\Cards\UpdateChecklistItem;
use App\Actions\Lists\DeleteList;
use App\Actions\Projects\ArchiveProject;
use App\Enums\ActivityEvent;
use App\Enums\CardPlace;
use App\Enums\PullRequestState;
use App\Exceptions\CardClaimedException;
use App\Models\Activity;
use App\Models\Agent;
use App\Models\BoardList;
use App\Models\Card;
use App\Models\Project;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->person = User::factory()->create();
    [$this->builder, $this->reviewer] = Agent::factory()->count(2)->create()
        ->each(fn (Agent $agent) => $agent->actingWith(ProjectAccess::everything()));
    $this->card = Card::factory()->for(Project::factory())->create();
});

function claim(Card $card, Agent $agent): Card
{
    return app(ClaimCard::class)->handle($agent, $card);
}

it('gives a card to one agent only, and not twice to the same one', function () {
    claim($this->card, $this->builder);

    foreach ([$this->builder, $this->reviewer] as $agent) {
        expect(fn () => claim($this->card, $agent))
            ->toThrow(CardClaimedException::class, "{$this->card->key} is already claimed by {$this->builder->name}.");
    }

    expect($this->card->fresh()->isClaimedBy($this->builder))->toBeTrue()
        ->and($this->person->can('claim', $this->card))->toBeFalse()
        ->and(Activity::sole())
        ->event->toBe(ActivityEvent::CardClaimed)
        ->actor_type->toBe('agent')
        ->actor_name->toBe($this->builder->name);
});

it('keeps other agents from changing a claimed card, but not people or the agent that holds it', function (Closure $change) {
    $item = app(AddChecklistItem::class)->handle($this->person, $this->card, 'Item');
    $link = app(AddLink::class)->handle($this->person, $this->card, 'https://github.com/example/app/pull/1');
    $blocker = Card::factory()->create();
    app(AddBlocker::class)->handle($this->person, $this->card, $blocker);
    claim($this->card, $this->builder);
    $before = Activity::count();

    $attempt = fn (User|Agent $actor) => $change->call($this, $actor, $this->card, $item, $link, $blocker);

    expect(fn () => $attempt($this->reviewer))
        ->toThrow(AuthorizationException::class, "{$this->card->key} is claimed by {$this->builder->name}.")
        ->and(Activity::count())->toBe($before);

    DB::beginTransaction();
    $attempt($this->person);
    expect(Activity::count())->toBeGreaterThan($before);
    DB::rollBack();

    $attempt($this->builder);
    expect(Activity::count())->toBeGreaterThan($before);
})->with([
    'edit' => fn ($actor, $card) => app(UpdateCard::class)->handle($actor, $card, 1, 'New', null, null),
    'move' => fn ($actor, $card) => app(MoveCard::class)->handle($actor, $card, BoardList::factory()->create()),
    'reorder' => fn ($actor, $card) => app(MoveCard::class)->handle($actor, $card, $card->list, CardPlace::Top),
    'archive' => fn ($actor, $card) => app(ArchiveCard::class)->handle($actor, $card),
    'delete' => fn ($actor, $card) => app(DeleteCard::class)->handle($actor, $card),
    'release' => fn ($actor, $card) => app(ReleaseCard::class)->handle($actor, $card),
    'labels' => fn ($actor, $card) => app(SetCardLabels::class)->handle($actor, $card, ['bug']),
    'add to checklist' => fn ($actor, $card) => app(AddChecklistItem::class)->handle($actor, $card, 'New'),
    'edit checklist' => fn ($actor, $card, $item) => app(UpdateChecklistItem::class)->handle($actor, $item, 'New', true),
    'remove from checklist' => fn ($actor, $card, $item) => app(RemoveChecklistItem::class)->handle($actor, $item),
    'add link' => fn ($actor, $card) => app(AddLink::class)->handle($actor, $card, 'https://example.com/new'),
    'remove link' => fn ($actor, $card, $item, $link) => app(RemoveLink::class)->handle($actor, $link),
    'mark pull request' => fn ($actor, $card, $item, $link) => app(SetPullRequestState::class)->handle($actor, $link, PullRequestState::Merged),
    'add blocker' => fn ($actor, $card) => app(AddBlocker::class)->handle($actor, $card, Card::factory()->create()),
    'remove blocker' => fn ($actor, $card, $item, $link, $blocker) => app(RemoveBlocker::class)->handle($actor, $card, $blocker),
]);

it('lets another agent comment on a claimed card', function () {
    claim($this->card, $this->builder);

    app(AddComment::class)->handle($this->reviewer, $this->card, 'Looks good');

    expect($this->card->comments()->sole()->author->is($this->reviewer))->toBeTrue();
});

it('lets any agent change a card nobody holds', function () {
    app(UpdateCard::class)->handle($this->reviewer, $this->card, 1, 'New', null, null);

    expect($this->card->fresh()->title)->toBe('New');
});

it('ends a claim when the card leaves its list', function (Closure $change) {
    claim($this->card, $this->builder);

    $change($this->person, $this->card);

    expect(Card::withTrashed()->find($this->card->id))->isClaimed()->toBeFalse()->claimed_by->toBeNull();
})->with([
    'move' => fn (User $person, Card $card) => app(MoveCard::class)->handle($person, $card, BoardList::factory()->create()),
    'archive' => fn (User $person, Card $card) => app(ArchiveCard::class)->handle($person, $card),
    'delete' => fn (User $person, Card $card) => app(DeleteCard::class)->handle($person, $card),
    'delete the list' => fn (User $person, Card $card) => app(DeleteList::class)->handle(User::factory()->admin()->create(), $card->list, BoardList::factory()->create()),
    'archive the project' => fn (User $person, Card $card) => app(ArchiveProject::class)->handle($person, $card->project),
]);

it('keeps a claim when the card moves within its list', function () {
    claim($this->card, $this->builder);

    app(MoveCard::class)->handle($this->person, $this->card, $this->card->list, CardPlace::Top);

    expect($this->card->fresh()->isClaimedBy($this->builder))->toBeTrue();
});

it('ends a claim on release, recorded once', function (string $who) {
    claim($this->card, $this->builder);

    app(ReleaseCard::class)->handle($this->{$who}, $this->card);
    app(ReleaseCard::class)->handle($this->{$who}, $this->card);

    expect(Activity::where('event', ActivityEvent::CardReleased)->sole()->properties)->toBe(['agent' => $this->builder->name])
        ->and(claim($this->card, $this->reviewer)->isClaimedBy($this->reviewer))->toBeTrue();
})->with(['builder', 'person']);

it('ends a claim after the time limit without activity by its agent', function () {
    $this->freezeSecond();
    claim($this->card, $this->builder);

    $this->travel(119)->minutes();
    app(AddComment::class)->handle($this->person, $this->card, 'Still there?');
    app(AddComment::class)->handle($this->builder, Card::factory()->create(), 'On another card');
    expect($this->card->fresh()->isClaimed())->toBeTrue()
        ->and(Card::unclaimed()->whereKey($this->card)->exists())->toBeFalse();

    $this->travel(1)->minutes();
    expect($this->card->fresh()->isClaimed())->toBeFalse()
        ->and(Card::unclaimed()->whereKey($this->card)->exists())->toBeTrue();

    app(UpdateCard::class)->handle($this->reviewer, $this->card, 1, 'New', null, null);
    expect(claim($this->card, $this->reviewer)->isClaimedBy($this->reviewer))->toBeTrue();
});

it('extends a claim each time its agent does something on the card', function () {
    $this->freezeSecond();
    claim($this->card, $this->builder);

    $this->travel(100)->minutes();
    app(AddComment::class)->handle($this->builder, $this->card, 'Working on it');

    $this->travel(100)->minutes();
    expect($this->card->fresh()->isClaimedBy($this->builder))->toBeTrue();

    $this->travel(20)->minutes();
    app(AddComment::class)->handle($this->builder, $this->card, 'Too late');
    expect($this->card->fresh()->isClaimed())->toBeFalse();
});

it('uses the time limit from the settings', function () {
    config(['tarmac.claim_minutes' => 5]);
    claim($this->card, $this->builder);

    $this->travel(6)->minutes();

    expect($this->card->fresh()->isClaimed())->toBeFalse();
});

it('starts without a claim after a card is restored', function () {
    claim($this->card, $this->builder);
    app(DeleteCard::class)->handle($this->builder, $this->card);
    app(RestoreCard::class)->handle($this->person, $this->card);

    expect(claim($this->card, $this->reviewer)->isClaimed())->toBeTrue();
});

it('picks the top card that is free, unblocked and visible', function () {
    $list = BoardList::factory()->create();
    $project = Project::factory()->create();
    $make = fn (array $state = []): Card => Card::factory()->for($list, 'list')->create(['project_id' => $project->id, ...$state]);
    $limited = Agent::factory()->create()->actingWith(ProjectAccess::only([$project->id]));

    $claimed = $make();
    claim($claimed, $this->builder);
    $blocked = $make();
    $blocker = Card::factory()->create();
    app(AddBlocker::class)->handle($this->person, $blocked, $blocker);
    $make(['archived_at' => now()]);
    $make(['deleted_at' => now()]);
    $make(['project_id' => Project::factory()->archived()->create()->id]);
    $hidden = $make(['project_id' => null]);
    $free = $make();
    $make();

    expect($list->nextCard($limited)->is($free))->toBeTrue()
        ->and($list->nextCard($this->reviewer)->is($hidden))->toBeTrue();

    app(ArchiveCard::class)->handle($this->person, $blocker);
    expect($list->nextCard($limited)->is($blocked))->toBeTrue();

    app(ReleaseCard::class)->handle($this->person, $claimed);
    expect($list->nextCard($limited)->is($claimed))->toBeTrue()
        ->and(BoardList::factory()->create()->nextCard($limited))->toBeNull();
});
