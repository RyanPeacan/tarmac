<?php

declare(strict_types=1);

use App\Access\ProjectAccess;
use App\Actions\Cards\AddBlocker;
use App\Actions\Cards\AddChecklistItem;
use App\Actions\Cards\AddComment;
use App\Actions\Cards\AddLink;
use App\Actions\Cards\ArchiveCard;
use App\Actions\Cards\ClaimCard;
use App\Actions\Cards\DeleteComment;
use App\Actions\Cards\RemoveBlocker;
use App\Actions\Cards\RemoveChecklistItem;
use App\Actions\Cards\RemoveLink;
use App\Actions\Cards\SetCardLabels;
use App\Actions\Cards\SetPullRequestState;
use App\Actions\Cards\UpdateChecklistItem;
use App\Actions\Cards\UpdateComment;
use App\Actions\Cards\UpdateLink;
use App\Actions\Labels\CreateLabel;
use App\Actions\Labels\DeleteLabel;
use App\Actions\Labels\UpdateLabel;
use App\Enums\ActivityEvent;
use App\Enums\Color;
use App\Enums\PullRequestState;
use App\Exceptions\InvalidLinkException;
use App\Exceptions\LabelExistsException;
use App\Exceptions\LimitReachedException;
use App\Exceptions\NotAPullRequestException;
use App\Models\Activity;
use App\Models\Agent;
use App\Models\Card;
use App\Models\Comment;
use App\Models\Label;
use App\Models\Project;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->card = Card::factory()->create();
});

/**
 * @return list<ActivityEvent>
 */
function recorded(): array
{
    return Activity::orderBy('id')->pluck('event')->all();
}

it('lets people and agents edit and delete only their own comments', function () {
    $agent = Agent::factory()->create(['id' => $this->user->id])->actingWith(ProjectAccess::everything());
    $admin = User::factory()->admin()->create();
    $authors = [$this->user, $agent];

    foreach ($authors as $author) {
        $comment = app(AddComment::class)->handle($author, $this->card, 'Mine');

        foreach ([...array_filter($authors, fn ($other): bool => ! $other->is($author)), $admin] as $other) {
            expect(fn () => app(UpdateComment::class)->handle($other, $comment, 'Theirs'))->toThrow(AuthorizationException::class)
                ->and(fn () => app(DeleteComment::class)->handle($other, $comment))->toThrow(AuthorizationException::class);
        }

        app(UpdateComment::class)->handle($author, $comment, 'Better');
        app(UpdateComment::class)->handle($author, $comment, 'Better');
        expect($comment->fresh()->body)->toBe('Better');

        app(DeleteComment::class)->handle($author, $comment);
        expect(Comment::count())->toBe(0);
    }

    $events = [ActivityEvent::CommentAdded, ActivityEvent::CommentEdited, ActivityEvent::CommentDeleted];
    expect(recorded())->toBe([...$events, ...$events]);
});

it('keeps a checklist, recording each change once', function () {
    $item = app(AddChecklistItem::class)->handle($this->user, $this->card, 'Write it');
    app(UpdateChecklistItem::class)->handle($this->user, $item, 'Write it', true);
    app(UpdateChecklistItem::class)->handle($this->user, $item, 'Write it', true);
    expect($this->card->checklistItems()->sole())->text->toBe('Write it')->is_done->toBeTrue();

    app(RemoveChecklistItem::class)->handle($this->user, $item);
    expect($this->card->checklistItems()->count())->toBe(0)
        ->and(recorded())->toBe([ActivityEvent::ChecklistItemAdded, ActivityEvent::ChecklistItemEdited, ActivityEvent::ChecklistItemRemoved]);
});

it('keeps links, recording each change once', function () {
    $link = app(AddLink::class)->handle($this->user, $this->card, ' https://example.com/a?b=c ', 'Spec');
    expect($this->card->links()->sole())->url->toBe('https://example.com/a?b=c')->title->toBe('Spec');

    app(RemoveLink::class)->handle($this->user, $link);
    expect($this->card->links()->count())->toBe(0)
        ->and(recorded())->toBe([ActivityEvent::LinkAdded, ActivityEvent::LinkRemoved]);
});

it('refuses links that are not web addresses', function (string $url) {
    expect(fn () => app(AddLink::class)->handle($this->user, $this->card, $url))->toThrow(InvalidLinkException::class);
})->with(['javascript:alert(1)', 'javascript://example.com/%0aalert(1)', 'data:text/html,x', 'ftp://example.com', '//example.com', 'example.com', 'https://', 'https://ada:secret@example.com/x', 'https://secret@example.com', 'https://example.com/a b', "https://example.com\njavascript:x", '']);

it('keeps every web address a browser opens', function (string $url) {
    expect(app(AddLink::class)->handle($this->user, $this->card, $url)->fresh()->url)->toBe($url);
})->with([
    'HTTP://example.com',
    'http://localhost:8000/x#top',
    'https://example.com/app/[slug]/page.tsx',
    'https://example.com/a|b',
    'https://example.com/ü?q={x}',
    'https://example.com/@ada?to=ada@example.com',
    'https://пример.example/x',
    'https://例え.example/',
]);

it('recognises a pull request by its address', function (string $url, string $label) {
    $link = app(AddLink::class)->handle($this->user, $this->card, $url);

    expect($link->fresh())->pullRequestState()->toBe(PullRequestState::Open)->label()->toBe($label);
})->with([
    ['https://github.com/example/app/pull/12', 'app #12'],
    ['https://github.com/example/my.app_2-x/pull/12/files?w=1#diff', 'my.app_2-x #12'],
    ['HTTPS://GitHub.com/example/app/pull/12#issuecomment-1', 'app #12'],
    ['https://github.com/example/app/pull/12?tab=checks', 'app #12'],
    ['https://github.com/example/app/pull/12/files?file=/../a#/../b', 'app #12'],
    ['https://github.com/example/.github/pull/12/files/a..b', '.github #12'],
    ['https://bitbucket.org/example/app/pull-requests/7', 'app #7'],
    ['https://bitbucket.org/example/app/pull-requests/7/diff', 'app #7'],
]);

it('does not take another address for a pull request', function (string $url) {
    $link = app(AddLink::class)->handle($this->user, $this->card, $url);

    expect($link->fresh())->pullRequestState()->toBeNull()->label()->toBe($url)
        ->and(fn () => app(SetPullRequestState::class)->handle($this->user, $link, PullRequestState::Merged))->toThrow(NotAPullRequestException::class)
        ->and($link->fresh()->pull_request_state)->toBeNull();
})->with([
    'https://github.com.example.com/example/app/pull/12',
    'https://example.com/github.com/example/app/pull/12',
    'https://example.com/?u=https://github.com/example/app/pull/12',
    'https://notgithub.com/example/app/pull/12',
    'https://gist.github.com/example/app/pull/12',
    'https://github.com:8443/example/app/pull/12',
    'https://github.com/example/app/pulls',
    'https://github.com/example/app/issues/1',
    'https://github.com/example/app/pull/new',
    'https://github.com/example/app/pull/12abc',
    'https://github.com/example/app/pull-requests/12',
    'https://github.com/example/pull/12',
    'https://github.com/?/example/app/pull/12',
    'https://bitbucket.org/example/app/pull/7',
    'https://github.com/example/app/pull/12/../../../../other/page',
    'https://github.com/example/app/pull/12/%2E%2e/.%2e/issues/1',
    'https://github.com/example/app/pull/12/..?x',
    'https://github.com/example/app/pull/12/\\..\\..\\other',
    'https://github.com/example/../pull/12',
    'https://github.com/./app/pull/12',
]);

it('keeps the state of a pull request, recording each change once', function () {
    $link = app(AddLink::class)->handle($this->user, $this->card, 'https://github.com/example/app/pull/1');
    $set = fn (PullRequestState $state) => app(SetPullRequestState::class)->handle($this->user, $link, $state);

    $set(PullRequestState::Open);
    expect(recorded())->toBe([ActivityEvent::LinkAdded]);

    foreach ([PullRequestState::Merged, PullRequestState::Merged, PullRequestState::Closed, PullRequestState::Open] as $state) {
        $set($state);
        expect($link->fresh()->pullRequestState())->toBe($state);
    }

    expect(Activity::where('event', ActivityEvent::LinkEdited)->orderBy('id')->get()->map->detail()->all())
        ->toBe(['Pull request merged', 'Pull request closed', 'Pull request open'])
        ->and(Activity::latest('id')->first())->actor_name->toBe($this->user->name)
        ->properties->toEqual(['link_id' => $link->id, 'changed' => 'pull_request_state', 'state' => 'open']);
});

it('makes a pull request open again when its address changes, but not when its title does', function () {
    $link = app(AddLink::class)->handle($this->user, $this->card, 'https://github.com/example/app/pull/1');
    app(SetPullRequestState::class)->handle($this->user, $link, PullRequestState::Merged);

    app(UpdateLink::class)->handle($this->user, $link, $link->url, 'Title');
    expect($link->fresh()->pullRequestState())->toBe(PullRequestState::Merged);

    app(UpdateLink::class)->handle($this->user, $link, 'https://github.com/example/app/pull/2', 'Title');
    expect($link->fresh())->pullRequestState()->toBe(PullRequestState::Open)->pull_request_state->toBeNull();
});

it('keeps the text of links, checklists and comments out of the activity', function () {
    $link = app(AddLink::class)->handle($this->user, $this->card, 'https://example.com/a?token=secret', 'secret');
    app(RemoveLink::class)->handle($this->user, $link);
    $item = app(AddChecklistItem::class)->handle($this->user, $this->card, 'secret');
    app(UpdateChecklistItem::class)->handle($this->user, $item, 'secret 2', true);
    app(RemoveChecklistItem::class)->handle($this->user, $item);
    $comment = app(AddComment::class)->handle($this->user, $this->card, 'secret');
    app(UpdateComment::class)->handle($this->user, $comment, 'secret 2');
    app(DeleteComment::class)->handle($this->user, $comment);

    expect(Activity::count())->toBe(8)
        ->and(Activity::pluck('properties')->toJson())->not->toContain('secret')
        ->and(Activity::first()->properties)->toEqual(['link_id' => $link->id]);
});

it('sets the labels of a card and creates the ones that are new', function () {
    $bug = Label::factory()->create(['name' => 'Bug']);
    $old = Label::factory()->create(['name' => 'Old']);
    $this->card->labels()->attach($old);

    app(SetCardLabels::class)->handle($this->user, $this->card, [' bug ', '', '  ', 'Needs  design', 'needs design', 'Café', 'Cafe']);
    app(SetCardLabels::class)->handle($this->user, $this->card, ['Bug', 'Needs design', 'Café', 'Cafe']);

    expect($this->card->labels()->pluck('name')->all())->toEqualCanonicalizing(['Bug', 'Needs design', 'Café', 'Cafe'])
        ->and(Label::count())->toBe(5)
        ->and($this->card->labels()->whereKey($bug)->exists())->toBeTrue()
        ->and(recorded())->toBe([ActivityEvent::LabelCreated, ActivityEvent::LabelCreated, ActivityEvent::LabelCreated, ActivityEvent::CardLabelsChanged])
        ->and(Activity::latest('id')->first()->properties['removed'])->toBe('Old');
});

it('creates, edits and deletes labels, recording each change once', function () {
    $label = app(CreateLabel::class)->handle($this->user, 'Bug', Color::Red);
    $this->card->labels()->attach($label);
    app(UpdateLabel::class)->handle($this->user, $label, 'BUG', Color::Red);
    app(UpdateLabel::class)->handle($this->user, $label, 'BUG', Color::Red);
    $other = Label::factory()->create(['name' => 'Idea']);

    expect(fn () => app(CreateLabel::class)->handle($this->user, 'bug', Color::Red))->toThrow(LabelExistsException::class)
        ->and(fn () => app(UpdateLabel::class)->handle($this->user, $other, 'bug', Color::Red))->toThrow(LabelExistsException::class);

    app(DeleteLabel::class)->handle($this->user, $label);

    expect($this->card->labels()->count())->toBe(0)
        ->and(recorded())->toBe([ActivityEvent::LabelCreated, ActivityEvent::LabelEdited, ActivityEvent::LabelDeleted])
        ->and(Activity::latest('id')->first())->subject_type->toBe('label')->properties->toBe(['cards' => 1]);
});

it('lets someone with project limits add labels but not change shared ones', function () {
    $project = Project::factory()->create();
    $limited = User::factory()->create(['has_project_limits' => true]);
    $limited->limitedProjects()->attach($project);
    $card = Card::factory()->for($project)->create();

    app(SetCardLabels::class)->handle($limited, $card, ['New']);
    $label = Label::sole();

    expect($card->labels()->sole()->is($label))->toBeTrue()
        ->and(fn () => app(UpdateLabel::class)->handle($limited, $label, 'Other', Color::Red))->toThrow(AuthorizationException::class)
        ->and(fn () => app(DeleteLabel::class)->handle($limited, $label))->toThrow(AuthorizationException::class);
});

it('refuses every change to details outside the actor\'s projects', function (string $who) {
    $mine = Project::factory()->create();
    $person = User::factory()->create(['has_project_limits' => true]);
    $person->limitedProjects()->attach($mine);
    $actor = match ($who) {
        'limited person' => $person,
        'limited agent' => Agent::factory()->create()->actingWith(ProjectAccess::only([$mine->id])),
        'agent without access' => Agent::factory()->create(),
    };

    $hidden = Card::factory()->for(Project::factory())->create();
    $item = app(AddChecklistItem::class)->handle($this->user, $hidden, 'Item');
    $link = app(AddLink::class)->handle($this->user, $hidden, 'https://example.com');
    app(AddBlocker::class)->handle($this->user, $hidden, $this->card);
    $comment = Comment::factory()->for($hidden)->create(['author_type' => $actor->getMorphClass(), 'author_id' => $actor->id]);
    $visible = Card::factory()->for($mine)->create();
    app(AddBlocker::class)->handle($this->user, $visible, $hidden);
    $before = Activity::count();

    $changes = [
        fn () => app(AddComment::class)->handle($actor, $hidden, 'New'),
        fn () => app(UpdateComment::class)->handle($actor, $comment, 'New'),
        fn () => app(DeleteComment::class)->handle($actor, $comment),
        fn () => app(AddChecklistItem::class)->handle($actor, $hidden, 'New'),
        fn () => app(UpdateChecklistItem::class)->handle($actor, $item, 'New', true),
        fn () => app(RemoveChecklistItem::class)->handle($actor, $item),
        fn () => app(SetCardLabels::class)->handle($actor, $hidden, ['New']),
        fn () => app(AddLink::class)->handle($actor, $hidden, 'https://example.com'),
        fn () => app(RemoveLink::class)->handle($actor, $link),
        fn () => app(SetPullRequestState::class)->handle($actor, $link, PullRequestState::Merged),
        fn () => app(AddBlocker::class)->handle($actor, $hidden, $visible),
        fn () => app(AddBlocker::class)->handle($actor, $visible, $this->card),
        fn () => app(RemoveBlocker::class)->handle($actor, $hidden, $this->card),
        fn () => app(RemoveBlocker::class)->handle($actor, $visible, $hidden),
        ...($actor instanceof Agent ? [fn () => app(ClaimCard::class)->handle($actor, $hidden)] : []),
    ];

    foreach ($changes as $change) {
        expect($change)->toThrow(AuthorizationException::class);
    }

    expect(Activity::count())->toBe($before)
        ->and(Card::visibleTo($actor)->pluck('id')->all())->toBe($who === 'agent without access' ? [] : [$visible->id])
        ->and($visible->blockers()->visibleTo($actor)->count())->toBe(0)
        ->and($visible->isBlocked())->toBeTrue();
})->with(['limited person', 'limited agent', 'agent without access']);

it('does not say who holds a card the agent cannot see', function () {
    $holder = Agent::factory()->create()->actingWith(ProjectAccess::everything());
    app(ClaimCard::class)->handle($holder, $this->card);
    $limited = Agent::factory()->create()->actingWith(ProjectAccess::only([]));

    expect(fn () => app(AddLink::class)->handle($limited, $this->card, 'https://example.com'))
        ->toThrow(fn (AuthorizationException $exception) => expect($exception->getMessage())->not->toContain($holder->name));
});

it('changes nothing on a card that is off the board', function () {
    $comment = app(AddComment::class)->handle($this->user, $this->card, 'Mine');
    app(ArchiveCard::class)->handle($this->user, $this->card);

    expect(fn () => app(AddComment::class)->handle($this->user, $this->card, 'New'))->toThrow(AuthorizationException::class)
        ->and(fn () => app(UpdateComment::class)->handle($this->user, $comment, 'New'))->toThrow(AuthorizationException::class)
        ->and(fn () => app(SetCardLabels::class)->handle($this->user, $this->card, ['New']))->toThrow(AuthorizationException::class);
});

it('removes everything on a card along with it', function () {
    $other = Card::factory()->create();
    app(AddComment::class)->handle($this->user, $this->card, 'Mine');
    app(AddChecklistItem::class)->handle($this->user, $this->card, 'Item');
    app(AddLink::class)->handle($this->user, $this->card, 'https://example.com');
    app(SetCardLabels::class)->handle($this->user, $this->card, ['Bug']);
    app(AddBlocker::class)->handle($this->user, $this->card, $other);

    $this->card->forceDelete();

    foreach (['comments', 'checklist_items', 'card_links', 'card_label', 'card_blockers'] as $table) {
        expect(DB::table($table)->count())->toBe(0);
    }
    expect(Label::count())->toBe(1)->and(Card::count())->toBe(1);
});

it('limits how much one card can hold', function (string $relation, array $row, Closure $add, string $message) {
    $this->card->{$relation}()->createMany(array_fill(0, Card::MOST_PARTS, $row));

    expect(fn () => $add($this->user, $this->card))->toThrow(LimitReachedException::class, $message)
        ->and($this->card->{$relation}()->count())->toBe(Card::MOST_PARTS);
})->with([
    ['checklistItems', ['text' => 'One'], fn (User $user, Card $card) => app(AddChecklistItem::class)->handle($user, $card, 'More'), 'A card can have 200 checklist items at most.'],
    ['links', ['url' => 'https://example.com'], fn (User $user, Card $card) => app(AddLink::class)->handle($user, $card, 'https://example.com/more'), 'A card can have 200 links at most.'],
]);

it('limits how many cards one card can wait for, and how many can wait for it', function () {
    $others = Card::factory()->count(Card::MOST_PARTS)->for($this->card->list, 'list')->create();
    $full = Card::factory()->for($this->card->list, 'list')->create();
    $full->blockers()->attach($others);
    $add = app(AddBlocker::class);

    expect(fn () => $add->handle($this->user, $full, $this->card))->toThrow(LimitReachedException::class, 'A card can have 200 blockers at most.');
    $add->handle($this->user, $full, $others->first());
    expect($full->blockers()->count())->toBe(Card::MOST_PARTS);

    $full->blockers()->detach();
    $full->blocks()->attach($others);

    expect(fn () => $add->handle($this->user, $this->card, $full))->toThrow(LimitReachedException::class, "{$full->key} already blocks 200 cards")
        ->and($this->card->blockers()->count())->toBe(0);
});

it('limits how many labels there are, but still uses those', function () {
    Label::query()->insert(array_map(fn (int $number): array => ['name' => "Label {$number}", 'color' => 'gray'], range(1, Label::MOST)));
    $labels = app(SetCardLabels::class);
    $labels->handle($this->user, $this->card, ['Label 7']);

    expect(fn () => $labels->handle($this->user, $this->card, ['Label 7', 'New']))->toThrow(LimitReachedException::class)
        ->and(fn () => app(CreateLabel::class)->handle(User::factory()->admin()->create(), 'New', Color::Red))->toThrow(LimitReachedException::class)
        ->and(Label::count())->toBe(Label::MOST)
        ->and($this->card->labels()->pluck('name')->all())->toBe(['Label 7']);
});
