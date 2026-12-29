<?php

declare(strict_types=1);

use App\Access\ProjectAccess;
use App\Actions\Cards\AddBlocker;
use App\Actions\Cards\ClaimCard;
use App\Actions\Cards\RemoveBlocker;
use App\Actions\Cards\SetCardLabels;
use App\Actions\Cards\SetPullRequestState;
use App\Actions\Cards\UpdateCard;
use App\Actions\Cards\UpdateChecklistItem;
use App\Actions\Cards\UpdateLink;
use App\Actions\Users\SetProjectLimits;
use App\Enums\ActivityEvent;
use App\Enums\Color;
use App\Enums\PullRequestState;
use App\Filament\Pages\Board;
use App\Filament\Pages\ShowCard;
use App\Models\Agent;
use App\Models\BoardList;
use App\Models\Card;
use App\Models\CardLink;
use App\Models\Comment;
use App\Models\Label;
use App\Models\Project;
use App\Models\User;
use Filament\Forms\Components\Select;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Livewire\livewire;

beforeEach(function () {
    $this->list = BoardList::factory()->create(['name' => 'To do']);
    $this->card = Card::factory()->for($this->list, 'list')->create(['title' => 'Old title', 'description' => 'Old text']);
    $this->agent = Agent::factory()->create(['name' => 'Builder'])->actingWith(ProjectAccess::everything());
    actingAs($this->person = User::factory()->create(['name' => 'Sam']));
});

function open(Card $card): Testable
{
    return livewire(ShowCard::class, ['cardKey' => $card->key]);
}

/**
 * @return list<ActivityEvent>
 */
function happenedOn(Card $card): array
{
    return $card->activities()->orderBy('id')->get()->pluck('event')->all();
}

it('opens a card at its own address, linked from the board', function () {
    get("/cards/{$this->card->key}")->assertOk()->assertSee('Old title')->assertSee('Old text');
    get('/cards/'.strtolower($this->card->key))->assertOk();
    livewire(Board::class)->assertSeeHtml('href="'.url("/cards/{$this->card->key}").'"');
});

it('answers the same for a card someone cannot see as for one that does not exist', function () {
    [$mine, $other] = Project::factory()->count(2)->create();
    $hidden = Card::factory()->for($other)->create();
    $trashed = Card::factory()->for($other)->create();
    $trashed->delete();
    actingAs(limitedTo($mine));

    foreach ([$hidden->key, $trashed->key, $this->card->key, 'TAR-999999', (string) $hidden->id, 'TAR-', "{$hidden->key}x"] as $key) {
        get("/cards/{$key}")->assertNotFound()->assertDontSee($hidden->title);
    }
});

it('checks access again on an open page', function (Closure $use) {
    $project = Project::factory()->create();
    $card = Card::factory()->for($project)->create();
    actingAs($person = limitedTo($project));
    $page = open($card)->assertOk();

    app(SetProjectLimits::class)->handle(User::factory()->admin()->create(), $person, []);
    $person->refresh();

    $use($page)->assertNotFound();
    expect(happenedOn($card))->toBe([]);
})->with([
    'refresh' => [fn (Testable $page) => $page->call('$refresh')],
    'comment' => [fn (Testable $page) => $page->set('newComment', 'Hi')->call('addComment')],
    'archive' => [fn (Testable $page) => $page->call('archive')],
]);

it('edits the title and description', function () {
    open($this->card)
        ->call('startEditing')
        ->set('text.title', '')
        ->call('saveText')
        ->assertHasErrors(['text.title' => 'required'])
        ->set('text.title', '  New title ')
        ->set('text.description', "# New\n\n<script>alert(1)</script> [x](javascript:alert(1))")
        ->call('saveText')
        ->assertHasNoErrors()
        ->assertSeeHtml('<h1>New</h1>')
        ->assertDontSeeHtml('<script>alert(1)')
        ->assertDontSeeHtml('href="javascript:')
        ->assertSeeInOrder(['Sam', 'edited card', 'Title, description']);

    expect($this->card->fresh())->title->toBe('New title')->version->toBe(2);
});

it('shows what someone else wrote meanwhile and saves only what the person picks', function () {
    $page = open($this->card)->call('startEditing')->set('text.description', 'My text');
    app(UpdateCard::class)->handle($this->agent, $this->card, 1, 'Old title', 'Their text', null);

    $page->call('saveText')
        ->assertSeeInOrder(['Builder changed the description while you were editing', 'Their text'])
        ->assertSet('text.description', 'My text');
    expect($this->card->fresh()->description)->toBe('Their text');

    app(UpdateCard::class)->handle($this->agent, $this->card, 2, 'Old title', 'Their newer text', null);
    $page->call('keepMyText')->assertSee('Their newer text');
    expect($this->card->fresh()->description)->toBe('Their newer text');

    $page->call('keepMyText')->assertDontSee('while you were editing')->assertSet('textBefore', null);
    expect($this->card->fresh()->description)->toBe('My text');
});

it('takes their text but keeps the other field being typed', function () {
    $page = open($this->card)->call('startEditing')->set('text.title', 'My title')->set('text.description', 'My text');
    app(UpdateCard::class)->handle($this->agent, $this->card, 1, 'Old title', 'Their text', null);

    $page->call('$refresh')
        ->assertSee('Builder changed the description')
        ->call('useTheirText')
        ->assertSet('text', ['title' => 'My title', 'description' => 'Their text'])
        ->assertDontSee('while you were editing')
        ->call('saveText');

    expect($this->card->fresh())->title->toBe('My title')->description->toBe('Their text');
});

it('keeps both changes when they touch different things', function () {
    $project = Project::factory()->create();
    $page = open($this->card)->call('startEditing')->set('text.title', 'My title');
    app(UpdateCard::class)->handle($this->agent, $this->card, 1, 'Old title', 'Their text', $project);

    $page->call('saveText')->assertDontSee('while you were editing');

    expect($this->card->fresh())->title->toBe('My title')->description->toBe('Their text')->project_id->toBe($project->id);
});

it('keeps half-written text when the card is archived meanwhile', function () {
    $page = open($this->card)->call('startEditing')->set('text.title', 'My title')->set('newComment', 'My comment');
    $this->card->forceFill(['archived_at' => now()])->save();

    $page->call('saveText')->call('addComment')
        ->assertNotified('Your comment was not posted')
        ->assertSet('text.title', 'My title')
        ->assertSet('newComment', 'My comment')
        ->assertSeeHtml('id="card-title"');
    expect($this->card->fresh()->title)->toBe('Old title')->and(Comment::count())->toBe(0);

    $page->call('restore')->call('saveText')->call('addComment');
    expect($this->card->fresh()->title)->toBe('My title')->and(Comment::sole()->body)->toBe('My comment');
});

it('moves the card to another list and project', function () {
    $done = BoardList::factory()->create(['name' => 'Done']);
    $project = Project::factory()->create(['name' => 'Harbor']);
    $archived = Project::factory()->archived()->create();

    open($this->card)
        ->set('listId', (string) $done->id)
        ->set('projectId', (string) $project->id)
        ->assertSee('moved card · To do → Done')
        ->assertSee('edited card · Project')
        ->set('projectId', (string) $archived->id)
        ->assertNotified('The project was not changed')
        ->assertSet('projectId', (string) $project->id)
        ->set('listId', '999')
        ->assertNotified('The card could not be moved')
        ->assertSet('listId', (string) $done->id);

    expect($this->card->fresh())->list_id->toBe($done->id)->project_id->toBe($project->id);
});

it('offers a limited person only their own projects', function () {
    [$mine, $other] = Project::factory()->count(2)->sequence(['name' => 'Mine'], ['name' => 'Secret'])->create();
    $card = Card::factory()->for($mine)->create();
    actingAs(limitedTo($mine));

    open($card)
        ->assertDontSee('Secret')
        ->assertDontSee('No project')
        ->set('projectId', (string) $other->id)
        ->assertNotified('The project was not changed')
        ->set('projectId', '')
        ->assertNotified('The project was not changed');

    expect($card->fresh()->project_id)->toBe($mine->id);
});

it('adds and removes labels without dropping those of someone else', function () {
    $bug = Label::factory()->create(['name' => 'bug']);
    $this->card->labels()->attach($bug);
    $page = open($this->card);
    app(SetCardLabels::class)->handle($this->agent, $this->card, ['bug', 'docs']);

    $page->callAction('addLabels', ['labels' => ['BUG', 'New one']])->assertHasNoFormErrors();
    expect($this->card->labels()->orderBy('name')->pluck('name')->all())->toEqualCanonicalizing(['bug', 'docs', 'New one']);

    $page->call('removeLabel', $bug->id)->assertSee('Removed bug');
    expect($this->card->labels()->pluck('name')->all())->toEqualCanonicalizing(['docs', 'New one']);
});

it('keeps a checklist', function () {
    $page = open($this->card)
        ->set('newItem', '  Write <b>tests</b> ')
        ->call('addItem')
        ->assertSet('newItem', '')
        ->assertSee('Write <b>tests</b>')
        ->assertSee('0 of 1 done');
    $item = $this->card->checklistItems()->sole();

    $page->call('toggleItem', $item->id, true)
        ->assertSee('1 of 1 done')
        ->call('startEditingItem', $item->id)
        ->set('itemText', 'Write docs')
        ->call('saveItem')
        ->assertSet('editedItemId', null);
    expect($item->fresh())->text->toBe('Write docs')->is_done->toBeTrue();

    $page->call('removeItem', $item->id)->assertDontSee('Write docs');
    expect(happenedOn($this->card))->toBe([
        ActivityEvent::ChecklistItemAdded,
        ActivityEvent::ChecklistItemEdited,
        ActivityEvent::ChecklistItemEdited,
        ActivityEvent::ChecklistItemRemoved,
    ]);
});

it('never overwrites or loses the text of a checklist item silently', function () {
    $item = $this->card->checklistItems()->create(['text' => 'Old']);
    $page = open($this->card)->call('startEditingItem', $item->id)->set('itemText', 'Mine');
    app(UpdateChecklistItem::class)->handle($this->agent, $item, 'Theirs', true);

    $page->call('saveItem')->assertSee('Someone changed this to “Theirs”');
    expect($item->fresh()->text)->toBe('Theirs');
    $page->call('saveItem');
    expect($item->fresh())->text->toBe('Mine')->is_done->toBeTrue();

    $page->call('startEditingItem', $item->id)->set('itemText', 'Mine again');
    $item->delete();
    $page->call('$refresh')->assertSee('Someone removed this item')->call('saveItem');
    expect($this->card->checklistItems()->sole()->text)->toBe('Mine again');
});

it('ticks an item without putting back older text', function () {
    $item = $this->card->checklistItems()->create(['text' => 'Old']);
    $page = open($this->card);
    app(UpdateChecklistItem::class)->handle($this->agent, $item, 'Theirs', false);

    $page->call('toggleItem', $item->id, true);
    expect($item->fresh())->text->toBe('Theirs')->is_done->toBeTrue();
});

it('keeps links', function () {
    $page = open($this->card)
        ->callAction('addLink', ['url' => 'javascript:alert(1)'])
        ->assertHasFormErrors(['url'])
        ->setActionData(['url' => 'https://example.com/a', 'title' => 'Spec'])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertSeeHtml('href="https://example.com/a"');
    $link = $this->card->links()->sole();

    $page->mountAction('editLink', ['link' => $link->id])
        ->assertSchemaStateSet(['url' => 'https://example.com/a', 'title' => 'Spec'])
        ->setActionData(['url' => 'https://example.com/b']);
    $link->update(['title' => 'Theirs']);
    $page->callMountedAction();
    expect($page->errors()->first('mountedActions.0.data.url'))->toStartWith('Someone changed this link to “Theirs” (https://example.com/a).')
        ->and($link->fresh()->url)->toBe('https://example.com/a');
    $page->callMountedAction()->assertHasNoFormErrors();
    expect($link->fresh())->url->toBe('https://example.com/b')->title->toBe('Spec');

    $page->call('removeLink', $link->id)->assertDontSee('https://example.com/b');
    expect(happenedOn($this->card))->toBe([ActivityEvent::LinkAdded, ActivityEvent::LinkEdited, ActivityEvent::LinkRemoved]);
});

it('shows pull requests apart from other links, each in a new tab', function () {
    open($this->card)->assertDontSee('Pull requests');
    $this->card->links()->create(['url' => 'https://example.com/a', 'title' => 'Spec']);
    open($this->card)->assertDontSee('Pull requests');
    $merged = $this->card->links()->create(['url' => 'https://github.com/example/app/pull/1']);
    $this->card->links()->create(['url' => 'https://bitbucket.org/example/site/pull-requests/2', 'title' => 'The site']);
    app(SetPullRequestState::class)->handle($this->person, $merged, PullRequestState::Merged);

    $page = open($this->card)
        ->assertSeeInOrder(['Pull requests', 'Merged pull request:', 'app #1', '(opens in a new tab)', 'Open pull request:', 'The site', '(opens in a new tab)', 'Links', 'Spec', '(opens in a new tab)', 'Add link'])
        ->assertSeeHtml(['data-pull-request="merged"', 'data-pull-request="open"', 'aria-label="Remove link app #1"']);

    foreach ($this->card->links as $link) {
        $page->assertSeeHtml('href="'.$link->url.'" title="'.$link->url.'" target="_blank" rel="noopener noreferrer"');
    }

    $page->call('removeLink', $merged->id)->assertDontSee('app #1')->assertSee('The site');
});

it('sets the state of a pull request where its link is edited', function () {
    $link = $this->card->links()->create(['url' => 'https://github.com/example/app/pull/1']);
    $edit = fn (array $data) => open($this->card)->callAction('editLink', $data, ['link' => $link->id])->assertHasNoFormErrors();
    $state = fn (): ?PullRequestState => $link->fresh()->pullRequestState();

    open($this->card)->mountAction('editLink', ['link' => $link->id])
        ->assertSchemaComponentVisible('state')
        ->assertSchemaComponentExists('state', checkComponentUsing: fn (Select $field): bool => $field->getOptions() === ['open' => 'Open', 'merged' => 'Merged', 'closed' => 'Closed'])
        ->assertSchemaStateSet(['state' => PullRequestState::Open]);

    $edit(['state' => 'merged']);
    expect($state())->toBe(PullRequestState::Merged);
    $edit(['title' => 'Title']);
    expect($state())->toBe(PullRequestState::Merged);
    $edit(['url' => 'https://github.com/example/app/pull/2']);
    expect($state())->toBe(PullRequestState::Open);
    $edit(['url' => 'https://github.com/example/app/pull/3', 'state' => 'closed']);
    expect($state())->toBe(PullRequestState::Closed);
    $edit(['url' => 'https://example.com', 'state' => 'merged']);
    expect($link->fresh()->pull_request_state)->toBeNull();

    open($this->card)->mountAction('editLink', ['link' => $link->id])->assertSchemaComponentHidden('state');
});

it('says when someone else marked the pull request being edited', function () {
    $link = $this->card->links()->create(['url' => 'https://github.com/example/app/pull/1']);
    $page = open($this->card)->mountAction('editLink', ['link' => $link->id])->setActionData(['title' => 'Mine']);
    app(SetPullRequestState::class)->handle($this->person, $link, PullRequestState::Merged);

    $page->callMountedAction();
    expect($page->errors()->first('mountedActions.0.data.url'))->toBe('Someone changed this link to https://github.com/example/app/pull/1, marked as merged. Save again to keep yours.')
        ->and($link->fresh()->title)->toBeNull();
});

it('keeps what is chosen when someone else changes the kind or state of the link meanwhile', function (string $url, string $theirs, ?PullRequestState $theirState, array $mine, string $savedUrl, ?PullRequestState $savedState) {
    $link = $this->card->links()->create(['url' => $url]);
    $page = open($this->card)->mountAction('editLink', ['link' => $link->id])->setActionData($mine);
    app(UpdateLink::class)->handle($this->person, $link, $theirs, null);
    if ($theirState !== null) {
        app(SetPullRequestState::class)->handle($this->person, $link, $theirState);
    }

    $page->callMountedAction();
    expect($page->errors()->first('mountedActions.0.data.url'))->toStartWith("Someone changed this link to {$theirs}");
    $page->callMountedAction()->assertHasNoFormErrors();

    expect($link->fresh())->url->toBe($savedUrl)->pullRequestState()->toBe($savedState);
})->with(function () {
    $page = 'https://example.com';
    $pull = 'https://github.com/example/app/pull/1';
    $other = 'https://github.com/example/app/pull/2';

    return [
        'became a pull request' => [$page, $pull, null, ['title' => 'Mine'], $page, null],
        'stopped being one' => [$pull, $page, null, ['state' => 'closed'], $pull, PullRequestState::Closed],
        'got the same state' => [$pull, $pull, PullRequestState::Merged, ['url' => $other, 'state' => 'merged'], $other, PullRequestState::Merged],
    ];
});

it('changes only what belongs to the card', function () {
    $other = Card::factory()->create();
    $item = $other->checklistItems()->create(['text' => 'Other']);
    $link = $other->links()->create(['url' => 'https://example.com']);
    $comment = Comment::factory()->for($other)->for($this->person, 'author')->create();

    open($this->card)
        ->call('toggleItem', $item->id, true)
        ->call('removeItem', $item->id)
        ->call('removeLink', $link->id)
        ->callAction('editLink', ['url' => 'https://github.com/example/app/pull/1'], ['link' => $link->id])
        ->unmountAction()
        ->call('startEditingComment', $comment->id)
        ->assertSet('editedCommentId', null)
        ->callAction('deleteComment', arguments: ['comment' => $comment->id]);

    expect($item->fresh()->is_done)->toBeFalse()->and($link->fresh()?->url)->toBe('https://example.com')->and($comment->fresh())->not->toBeNull();
});

it('names blockers, and explains one that would go in a circle', function () {
    $blocker = Card::factory()->for($this->list, 'list')->create();
    $page = open($this->card)
        ->callAction('addBlocker', ['blocker' => $blocker->id])
        ->assertHasNoFormErrors()
        ->assertSeeInOrder(["Blocked by {$blocker->key}", $blocker->title, "Waiting on {$blocker->key}"]);
    open($blocker)
        ->assertSeeInOrder(['Blocks', $this->card->key])
        ->callAction('addBlocker', ['blocker' => $this->card->id])
        ->assertHasFormErrors(['blocker' => "{$this->card->key} already waits for this card, so neither could ever start."]);

    $page->call('removeBlocker', $blocker->id)->assertDontSee('Waiting on');
    expect(happenedOn($this->card))->toBe([ActivityEvent::BlockerAdded, ActivityEvent::BlockerRemoved]);
});

it('never names a card someone cannot see', function () {
    [$mine, $other] = Project::factory()->count(2)->create();
    $card = Card::factory()->for($mine)->for($this->list, 'list')->create();
    [$blocker, $past, $waiting] = Card::factory()->count(3)->for($other)->for($this->list, 'list')->create();
    $visible = Card::factory()->for($mine)->for($this->list, 'list')->create();
    foreach ([$blocker, $past, $visible] as $one) {
        app(AddBlocker::class)->handle($this->agent, $card, $one);
    }
    app(RemoveBlocker::class)->handle($this->agent, $card, $past);
    app(AddBlocker::class)->handle($this->agent, $waiting, $card);
    actingAs(limitedTo($mine));

    open($card)
        ->assertSee("Blocked by {$visible->key} and a card you can’t see")
        ->assertSee('Blocks a card you can’t see')
        ->assertSeeInOrder(['added a blocker', '· a card you can’t see', 'added a blocker', '· a card you can’t see', "· {$visible->key}", 'removed a blocker', '· a card you can’t see'])
        ->assertDontSee([$blocker->key, $past->key, $waiting->key, $blocker->title, $past->title, $waiting->title])
        ->call('removeBlocker', $blocker->id)
        ->assertNotified('The blocker was not removed')
        ->callAction('addBlocker', ['blocker' => $waiting->id])
        ->assertHasFormErrors(['blocker']);

    expect($card->blockers()->count())->toBe(2);
});

it('comments, and edits only the person\'s own comments', function () {
    $theirs = Comment::factory()->for($this->card)->for($this->agent, 'author')->create(['body' => 'From the **agent**']);
    $page = open($this->card)
        ->assertSeeInOrder(['Builder', 'Agent', 'From the'])
        ->assertSeeHtml('<strong>agent</strong>')
        ->call('addComment')
        ->assertHasErrors(['newComment' => 'required'])
        ->set('newComment', 'Looks right <img src=x>')
        ->call('addComment')
        ->assertDontSeeHtml('<img src=x>');
    $mine = $this->card->comments()->latest('id')->firstOrFail();

    $page->call('startEditingComment', $theirs->id)->assertSet('editedCommentId', null)
        ->call('startEditingComment', $mine->id)
        ->set('commentText', 'Looks wrong')
        ->call('saveComment');
    expect($mine->fresh()->body)->toBe('Looks wrong');

    $page->callAction('deleteComment', arguments: ['comment' => $theirs->id])->assertNotified('The comment was not deleted')
        ->callAction('deleteComment', arguments: ['comment' => $mine->id])
        ->assertDontSee('Looks wrong')
        ->assertSee('deleted a comment');
    expect(Comment::sole()->is($theirs))->toBeTrue();
});

it('shows who holds the card and lets a person release it', function () {
    app(ClaimCard::class)->handle($this->agent, $this->card);
    $this->travel(24)->minutes();

    open($this->card)
        ->assertSeeInOrder(['Claimed by', 'Builder', 'for 24 minutes', 'Release'])
        ->call('release')
        ->assertSee('No agent')
        ->assertSee('released card');

    expect($this->card->fresh()->isClaimed())->toBeFalse();
});

it('shows the claim and the comments of an agent in its colour', function () {
    $this->agent->update(['color' => Color::Purple]);
    $other = Agent::factory()->create(['color' => Color::Green]);
    app(ClaimCard::class)->handle($this->agent, $this->card);
    $first = Comment::factory()->for($this->card)->for($this->agent, 'author')->create();
    $second = Comment::factory()->for($this->card)->for($other, 'author')->create();
    $persons = Comment::factory()->for($this->card)->for($this->person, 'author')->create();
    $color = function (string $tagWith): ?string {
        preg_match('/<(?:div|li)[^>]*'.$tagWith.'[^>]*>/', open($this->card)->html(), $tag);
        expect($tag)->toHaveCount(1);

        return preg_match('/data-color="([^"]*)"/', $tag[0], $color) === 1 ? $color[1] : null;
    };

    expect($color('class="card-claim"'))->toBe('purple')
        ->and($color("wire:key=\"comment-{$first->id}\""))->toBe('purple')
        ->and($color("wire:key=\"comment-{$second->id}\""))->toBe('green')
        ->and($color("wire:key=\"comment-{$persons->id}\""))->toBeNull();

    $this->agent->update(['color' => Color::Pink]);
    expect($color('class="card-claim"'))->toBe('pink')
        ->and($color("wire:key=\"comment-{$first->id}\""))->toBe('pink');
});

it('archives, deletes and restores a card, which is read-only meanwhile', function () {
    $page = open($this->card)
        ->call('archive')
        ->assertSee('This card is archived')
        ->assertDontSee('Edit description')
        ->assertDontSee('Add blocker')
        ->set('newItem', 'Sneaky')
        ->call('addItem')
        ->assertNotified('The item was not added')
        ->callAction('delete')
        ->assertSeeInOrder(['This card is in the trash', 'Deleted by Sam', 'Restore to To do']);
    expect($this->card->fresh()->trashed())->toBeTrue()->and($this->card->checklistItems()->count())->toBe(0);
    get("/cards/{$this->card->key}")->assertOk();

    $page->call('restore')->assertSee('Edit description');
    expect($this->card->fresh()->isOnBoard())->toBeTrue()
        ->and(happenedOn($this->card))->toBe([ActivityEvent::CardArchived, ActivityEvent::CardDeleted, ActivityEvent::CardRestored]);
});

it('says when the project is what keeps a card off the board', function () {
    $card = Card::factory()->for(Project::factory()->archived()->create(['name' => 'Harbor']))->create();

    open($card)->assertSee('until Harbor is restored')->assertDontSeeHtml('wire:click="restore"');
});

it('shows the newest entries first and older ones on request', function () {
    Comment::factory()->count(55)->for($this->card)->sequence(fn ($sequence) => ['body' => "Comment {$sequence->index}."])->create();

    open($this->card)
        ->assertDontSee('Comment 4.')
        ->assertSeeInOrder(['Comment 5.', 'Comment 54.'])
        ->call('showTimeline', 'activity')
        ->assertSee('No activity yet.')
        ->call('showTimeline', 'comments')
        ->call('showOlder')
        ->assertSee('Comment 0.')
        ->assertDontSee('Show older');
});

it('does not swap an unsaved edit for another one', function () {
    [$first, $second] = $this->card->checklistItems()->createMany([['text' => 'One'], ['text' => 'Two']]);
    [$older, $newer] = Comment::factory()->count(2)->for($this->card)->for($this->person, 'author')->create();

    open($this->card)
        ->call('startEditingItem', $first->id)
        ->call('startEditingItem', $second->id)
        ->assertSet('editedItemId', $second->id)
        ->set('itemText', 'Half')
        ->call('startEditingItem', $first->id)
        ->assertNotified('You are still editing another item')
        ->assertSet('editedItemId', $second->id)
        ->assertSet('itemText', 'Half')
        ->call('startEditingComment', $older->id)
        ->set('commentText', 'Half')
        ->call('startEditingComment', $newer->id)
        ->assertNotified('You are still editing another comment')
        ->assertSet('editedCommentId', $older->id)
        ->assertSet('commentText', 'Half')
        ->tap(fn () => $older->delete())
        ->call('startEditingComment', $newer->id)
        ->assertSet('editedCommentId', $newer->id);
});

it('keeps a dialog open with its text when the change fails', function (string $action, array $data, Closure $change) {
    $link = $this->card->links()->create(['url' => 'https://example.com']);
    $page = open($this->card)->mountAction($action, ['link' => $link->id])->setActionData($data);
    $change($this->card, $link);

    $page->callMountedAction()->assertActionMounted($action);
    expect($page->get('mountedActions.0.data'))->toMatchArray($data);
})->with([
    'labels' => ['addLabels', ['labels' => ['bug']], fn (Card $card) => $card->forceFill(['archived_at' => now()])->save()],
    'new link' => ['addLink', ['url' => 'https://example.com/mine'], fn (Card $card) => $card->forceFill(['archived_at' => now()])->save()],
    'removed link' => ['editLink', ['url' => 'https://example.com/mine'], fn (Card $card, CardLink $link) => $link->delete()],
]);

it('keeps a comment being edited on the page when newer ones arrive', function () {
    $mine = Comment::factory()->for($this->card)->for($this->person, 'author')->create();
    $page = open($this->card)->call('startEditingComment', $mine->id);
    Comment::factory()->count(50)->for($this->card)->create();

    $page->call('$refresh')->assertSeeHtml('id="card-comment-text"')->assertSee('Show older')
        ->call('showTimeline', 'activity')->assertSeeHtml('id="card-comment-text"');
});

it('says nothing about blocking once the card is finished', function () {
    $waiting = Card::factory()->for($this->list, 'list')->create();
    app(AddBlocker::class)->handle($this->agent, $waiting, $this->card);
    $page = open($this->card)->assertSee('Blocks');
    $this->list->forceFill(['is_finished' => true])->save();

    $page->call('$refresh')->assertDontSee($waiting->key);
});

it('needs no more queries for more comments and cards', function () {
    $project = Project::factory()->create();
    $add = function () use ($project): void {
        Comment::factory()->for($this->card)->for($this->person, 'author')->create();
        $this->card->blocks()->attach(Card::factory()->for($this->list, 'list')->for($project)->create());
        $this->card->blockers()->attach(Card::factory()->for($this->list, 'list')->for($project)->create());
    };
    $queries = function (): int {
        DB::enableQueryLog();
        DB::flushQueryLog();
        open($this->card);

        return count(DB::getQueryLog());
    };
    $add();
    $few = $queries();
    foreach (range(1, 5) as $ignored) {
        $add();
    }

    expect($queries())->toBe($few);
});

it('opens quickly when its comments are made to be slow', function () {
    $slow = str_repeat("- a\n", 20_000);
    Comment::factory()->count(30)->for($this->card)->sequence(fn ($sequence) => ['body' => "{$sequence->index}\n\n{$slow}<b>x</b>"])->create();
    $startedAt = microtime(true);

    open($this->card)->assertSeeHtml('class="is-plain"')->assertDontSeeHtml('<b>x</b>');

    expect(microtime(true) - $startedAt)->toBeLessThan(10);
});

it('stays small enough to open when its comments are made to be huge', function () {
    $quotes = str_repeat(str_repeat('>', 49)."a\n\n", 300);
    Comment::factory()->count(20)->for($this->card)->sequence(fn ($sequence) => ['body' => $sequence->index.$quotes])->create();

    foreach (range(1, 3) as $ignored) {
        $size = strlen((string) $this->get("/cards/{$this->card->key}")->assertOk()->assertSee('Only the start is shown')->getContent());
        expect($size)->toBeLessThan(1_500_000);
    }
});

it('says why a card takes no more', function () {
    $card = Card::factory()->create();
    $card->checklistItems()->createMany(array_fill(0, Card::MOST_PARTS, ['text' => 'One']));
    actingAs(User::factory()->create());

    livewire(ShowCard::class, ['cardKey' => $card->key])
        ->set('newItem', 'One more')
        ->call('addItem')
        ->assertNotified()
        ->assertSet('newItem', 'One more');

    expect($card->checklistItems()->count())->toBe(Card::MOST_PARTS);
});
