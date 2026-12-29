<?php

declare(strict_types=1);

use App\Access\ProjectAccess;
use App\Actions\Cards\MoveCard;
use App\Actions\Cards\SetPullRequestState;
use App\Enums\CardPlace;
use App\Enums\Color;
use App\Enums\PullRequestState;
use App\Filament\Pages\Board;
use App\Models\Agent;
use App\Models\BoardList;
use App\Models\Card;
use App\Models\CardLink;
use App\Models\Comment;
use App\Models\Label;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\DB;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Livewire\livewire;

beforeEach(function () {
    [$this->todo, $this->review] = BoardList::factory()->count(2)->sequence(['name' => 'To do'], ['name' => 'Review'])->create();
    actingAs($this->person = User::factory()->create());
});

it('shows lists and cards in order', function () {
    $second = Card::factory()->for($this->todo, 'list')->create(['title' => 'Second']);
    $first = Card::factory()->for($this->todo, 'list')->create(['title' => 'First', 'position' => $second->position - 10]);
    Card::factory()->for($this->review, 'list')->create(['title' => '<b>Third</b>']);
    Card::factory()->for($this->review, 'list')->archived()->create(['title' => 'Archived']);

    get('/')->assertOk()
        ->assertSeeInOrder(['To do', $first->key, 'First', $second->key, 'Second', 'Review', '<b>Third</b>'])
        ->assertDontSee('Archived');
});

it('shows what is on a card', function () {
    $blocker = Card::factory()->for($this->review, 'list')->create();
    $finished = Card::factory()->for(BoardList::factory()->finished(), 'list')->create();
    $card = Card::factory()->for($this->todo, 'list')->for(Project::factory()->create(['name' => 'Harbor']))->create();
    $card->forceFill(['claimed_by' => Agent::factory()->create(['name' => 'Builder'])->id, 'claim_active_at' => now()->subMinutes(3)])->save();
    $card->blockers()->attach([$blocker->id, $finished->id]);
    $card->labels()->attach(Label::factory()->create(['name' => 'bug']));
    $card->checklistItems()->createMany([['text' => 'One', 'is_done' => true], ['text' => 'Two', 'is_done' => false]]);
    Comment::factory()->count(2)->for($card)->create();

    livewire(Board::class)
        ->assertSeeInOrder(['Builder', '3m ago', $card->key, 'Harbor', $card->title, 'Blocked by', $blocker->key, 'bug', '1/2', '2', 'comments'])
        ->assertDontSeeHtml("<strong>{$blocker->key} and {$finished->key}</strong>")
        ->assertSee('1 agent working');

    $this->travel(3)->hours();
    livewire(Board::class)->assertDontSee('Builder');
});

it('shows a claimed card in the colour of its agent', function () {
    [$purple, $green] = Agent::factory()->count(2)->sequence(['color' => Color::Purple], ['color' => Color::Green])->create();
    [$first, $second, $expired, $free] = Card::factory()->count(4)->for($this->todo, 'list')->create();
    $first->forceFill(['claimed_by' => $purple->id, 'claim_active_at' => now()])->save();
    $second->forceFill(['claimed_by' => $green->id, 'claim_active_at' => now()])->save();
    $expired->forceFill(['claimed_by' => $purple->id, 'claim_active_at' => now()->subDay()])->save();
    $color = function (Card $card): ?string {
        preg_match('/<article[^>]*data-key="'.$card->key.'"[^>]*>/', livewire(Board::class)->html(), $tag);
        expect($tag)->toHaveCount(1);

        return preg_match('/data-color="([^"]*)"/', $tag[0], $color) === 1 ? $color[1] : null;
    };

    expect($color($first))->toBe('purple')
        ->and($color($second))->toBe('green')
        ->and($color($expired))->toBeNull()
        ->and($color($free))->toBeNull();

    $purple->update(['color' => Color::Pink]);
    expect($color($first))->toBe('pink');
});

it('shows one icon for the pull requests on a card', function (array $states, ?string $shown) {
    $card = Card::factory()->for($this->todo, 'list')->create();
    $card->links()->create(['url' => 'https://example.com']);

    foreach ($states as $number => $state) {
        $link = $card->links()->create(['url' => "https://github.com/example/app/pull/{$number}"]);
        app(SetPullRequestState::class)->handle($this->person, $link, $state);
    }

    $board = livewire(Board::class);

    if ($shown === null) {
        $board->assertDontSeeHtml('data-pull-request')->assertDontSeeHtml('board-card-foot');
    } else {
        $board->assertSeeHtml("data-pull-request=\"{$shown}\"")->assertSee(ucfirst($shown).' pull request');
        expect(substr_count($board->html(), 'data-pull-request='))->toBe(1);
    }
})->with([
    'none' => [[], null],
    'open' => [[PullRequestState::Open], 'open'],
    'merged' => [[PullRequestState::Merged], 'merged'],
    'closed' => [[PullRequestState::Closed], 'closed'],
    'open first' => [[PullRequestState::Closed, PullRequestState::Merged, PullRequestState::Open], 'open'],
    'merged before closed' => [[PullRequestState::Closed, PullRequestState::Merged], 'merged'],
]);

it('moves a card within a list and to another one', function () {
    [$one, $two, $three] = Card::factory()->count(3)->for($this->todo, 'list')->create();

    $board = livewire(Board::class)
        ->call('moveCard', $three->id, $this->todo->id, 'before', $two->id)
        ->call('moveCard', $one->id, $this->todo->id, 'after', $three->id);
    expect(cardOrder($this->todo))->toBe([$three->id, $one->id, $two->id]);

    $board->call('moveCard', $two->id, $this->todo->id, 'top')
        ->call('moveCard', $three->id, $this->review->id)
        ->assertSeeInOrder([$two->key, $one->key, $three->key]);
    expect(cardOrder($this->todo))->toBe([$two->id, $one->id])->and(cardOrder($this->review))->toBe([$three->id]);
});

it('places a card between two visible cards in the full list when filtered', function () {
    $project = Project::factory()->create();
    $moved = Card::factory()->for($this->review, 'list')->for($project)->create();
    $first = Card::factory()->for($this->todo, 'list')->for($project)->create();
    $hidden = Card::factory()->for($this->todo, 'list')->create();
    $last = Card::factory()->for($this->todo, 'list')->for($project)->create();

    livewire(Board::class)
        ->set('project', (string) $project->id)
        ->assertDontSee($hidden->title)
        ->call('moveCard', $moved->id, $this->todo->id, 'after', $first->id)
        ->assertSeeInOrder([$first->title, $moved->title, $last->title]);

    expect(cardOrder($this->todo))->toBe([$first->id, $moved->id, $hidden->id, $last->id]);
});

it('explains a move that no longer fits the board', function (Closure $change) {
    [$card, $anchor] = Card::factory()->count(2)->for($this->todo, 'list')->create();
    $board = livewire(Board::class);
    $change($card, $anchor);

    $board->call('moveCard', $card->id, $this->todo->id, 'after', $anchor->id)
        ->assertOk()
        ->assertReturned(false)
        ->assertNotified('The card could not be moved');
})->with([
    'the card was archived' => [fn (Card $card) => $card->forceFill(['archived_at' => now()])->save()],
    'its new neighbour went elsewhere' => [fn (Card $card, Card $anchor) => $anchor->forceFill(['list_id' => BoardList::factory()->create()->id])->save()],
    'its new neighbour was deleted' => [fn (Card $card, Card $anchor) => $anchor->delete()],
]);

it('says where a moved card went when it is no longer on screen', function () {
    [$first, $second] = Card::factory()->count(2)->for($this->todo, 'list')->create();
    $first->forceFill(['claimed_by' => Agent::factory()->create()->id, 'claim_active_at' => now()])->save();
    Card::factory()->count(50)->for($this->review, 'list')->create();
    $lastShown = cardOrder($this->review)[49];

    livewire(Board::class)
        ->call('moveCard', $second->id, $this->review->id)
        ->assertNotified("{$second->key} moved to Review, below the cards shown")
        ->assertDontSee($second->title);
    livewire(Board::class)
        ->call('moveCard', $second->id, $this->review->id, 'after', $lastShown)
        ->assertNotNotified()
        ->assertSee($second->title);
    livewire(Board::class)
        ->set('agent', (string) $first->claimed_by)
        ->call('moveCard', $first->id, $this->review->id)
        ->assertNotified("{$first->key} moved, but the filters hide it");
});

it('shows a card an agent moved after a refresh', function () {
    $card = Card::factory()->for($this->todo, 'list')->create();
    $other = Card::factory()->for($this->review, 'list')->create();
    $board = livewire(Board::class)->assertSeeInOrder([$card->key, $other->key]);

    app(MoveCard::class)->handle(Agent::factory()->create()->actingWith(ProjectAccess::everything()), $card, $this->review, CardPlace::Bottom);

    $board->call('$refresh')->assertSeeInOrder([$other->key, $card->key]);
});

it('loads 50 cards at a time without more queries for more cards', function () {
    Card::factory()->for($this->todo, 'list')->for(Project::factory())->create();
    $queries = function (): int {
        DB::enableQueryLog();
        DB::flushQueryLog();
        livewire(Board::class);

        return count(DB::getQueryLog());
    };
    $few = $queries();

    $position = Card::query()->max('position');
    Card::query()->insert(array_map(fn (int $number): array => [
        'title' => "Numbered {$number}.",
        'list_id' => $this->todo->id,
        'position' => $position + $number,
    ], range(1, 119)));
    CardLink::query()->insert(Card::query()->pluck('id')->map(fn (int $id): array => ['card_id' => $id, 'url' => 'https://github.com/example/app/pull/1'])->all());

    expect($queries())->toBe($few);

    livewire(Board::class)
        ->assertSee('Numbered 49.')->assertDontSee('Numbered 50.')
        ->call('showMore', $this->todo->id)
        ->assertSee('Numbered 99.')->assertDontSee('Numbered 100.')->assertSee('Show 20 more')
        ->call('showMore', $this->todo->id)
        ->assertSee('Numbered 119.')->assertDontSeeHtml('board-more');
});

it('combines filters and keeps them in the address', function () {
    $project = Project::factory()->create(['name' => 'Harbor']);
    $label = Label::factory()->create(['name' => 'bug']);
    $agent = Agent::factory()->create(['name' => 'Builder']);
    [$match, $noLabel, $noAgent, $otherText] = Card::factory()->count(4)->for($this->todo, 'list')->for($project)
        ->sequence(['title' => 'Fix 100% tides'], ['title' => 'No label tides'], ['title' => 'No agent tides'], ['title' => 'Something else'])
        ->create();
    Card::factory()->for($this->todo, 'list')->create(['title' => 'No project tides']);
    $label->cards()->attach([$match->id, $noAgent->id, $otherText->id]);
    Card::query()->whereKey([$match->id, $noLabel->id, $otherText->id])->update(['claimed_by' => $agent->id, 'claim_active_at' => now()]);

    get("/?project={$project->id}&label={$label->id}&agent={$agent->id}&search=TIDES")
        ->assertSee($match->title)
        ->assertSee(['1 / 5', 'Showing 1 of 5 cards', 'Project: Harbor', 'Label: bug', 'Agent: Builder', 'Search: “TIDES”'])
        ->assertDontSee([$noLabel->title, $noAgent->title, $otherText->title, 'No project tides']);

    livewire(Board::class)
        ->set('search', '%')->assertSee('Showing 1 of 5 cards')
        ->set('search', strtolower($noLabel->key))->assertSee($noLabel->title)->assertDontSee($match->title)
        ->call('clearFilters')->assertSee([$match->title, $otherText->title])->assertDontSee('Showing');
});

it('ignores filters that make no sense', function (string $query) {
    Card::factory()->for($this->todo, 'list')->create();

    get("/?{$query}")->assertOk();
})->with(['project=abc', 'project[]=1', 'label=99999', 'agent=-1', 'search[]=x']);

it('adds a card at the bottom of a list', function () {
    $project = Project::factory()->create();
    $above = Card::factory()->for($this->todo, 'list')->create();

    livewire(Board::class)->call('addCard', $this->todo->id, ' Rotate the keys ', $project->id)->assertReturned(true)->assertSee('Rotate the keys');

    $card = Card::query()->latest('id')->firstOrFail();
    expect($card)->title->toBe('Rotate the keys')->project_id->toBe($project->id)
        ->and(cardOrder($this->todo))->toBe([$above->id, $card->id]);
});

it('refuses a quick card without a usable title', function (string $title) {
    livewire(Board::class)->call('addCard', $this->todo->id, $title)->assertReturned(false)->assertNotified('The card could not be added');

    expect(Card::count())->toBe(0);
})->with(['  ', str_repeat('a', 256)]);

it('says so when the filters hide a new card', function () {
    livewire(Board::class)->set('search', 'tides')
        ->call('addCard', $this->todo->id, 'Rotate the keys')
        ->assertNotified(Card::sole()->key.' added, but the filters hide it');
});

it('says so when the filters hide a card from the dialog', function () {
    livewire(Board::class)->set('search', 'tides')
        ->callAction('newCard', ['title' => 'Rotate the keys', 'list' => $this->todo->id])
        ->assertNotified(Card::sole()->key.' added, but the filters hide it');
});

it('adds a card with everything from the dialog', function () {
    $project = Project::factory()->create();
    Label::factory()->create(['name' => 'bug']);

    livewire(Board::class)
        ->callAction('newCard', ['title' => '', 'list' => $this->review->id])
        ->assertHasFormErrors(['title' => 'required']);
    livewire(Board::class)
        ->callAction('newCard', [
            'title' => 'Email a receipt',
            'list' => $this->review->id,
            'project' => $project->id,
            'labels' => ['bug'],
            'description' => 'After payment',
        ])
        ->assertHasNoFormErrors();

    expect(Card::sole())
        ->title->toBe('Email a receipt')
        ->description->toBe('After payment')
        ->list_id->toBe($this->review->id)
        ->project_id->toBe($project->id)
        ->labels->pluck('name')->all()->toBe(['bug']);
});

it('keeps a limited person to their projects', function () {
    [$mine, $other] = Project::factory()->count(2)->sequence(['name' => 'Mine'], ['name' => 'Secret project'])->create();
    $card = Card::factory()->for($this->todo, 'list')->for($mine)->create();
    $hidden = Card::factory()->for($this->todo, 'list')->for($other)->create(['title' => 'Secret card']);
    $without = Card::factory()->for($this->todo, 'list')->create(['title' => 'No project card']);
    $agent = Agent::factory()->create(['name' => 'Secret agent']);
    $hidden->forceFill(['claimed_by' => $agent->id, 'claim_active_at' => now()])->save();
    $card->blockers()->attach([$hidden->id, $without->id]);
    actingAs(limitedTo($mine));

    get("/?project={$other->id}&agent={$agent->id}")->assertSee('Showing 0 of 1 card')->assertDontSee('Secret');
    $board = livewire(Board::class)
        ->assertSee([$card->title, '2 cards you can’t see'])
        ->assertDontSee(['Secret', $hidden->key, $without->title, 'No project']);

    $board->call('moveCard', $hidden->id, $this->review->id)->assertReturned(false)
        ->call('moveCard', $card->id, $this->todo->id, 'after', $hidden->id)->assertReturned(false)
        ->call('addCard', $this->todo->id, 'Sneaky', $other->id)->assertReturned(false)
        ->call('addCard', $this->todo->id, 'Sneaky', null)->assertReturned(false)
        ->callAction('newCard', ['title' => 'Sneaky', 'list' => $this->todo->id, 'project' => $other->id])->assertHasFormErrors(['project']);
    expect(Card::count())->toBe(3)->and($hidden->fresh()->list_id)->toBe($this->todo->id);

    $board->call('addCard', $this->todo->id, 'Allowed', $mine->id)->assertReturned(true);
});

it('offers no way to add cards to someone without projects', function () {
    actingAs(limitedTo());

    livewire(Board::class)->assertActionHidden('newCard')->assertDontSee('Add card');
});

it('keeps list settings from members', function () {
    get('/')->assertDontSee(['Settings for To do', url('/lists')]);

    livewire(Board::class)
        ->assertActionHidden('editList', ['list' => $this->todo->id])
        ->assertActionHidden('deleteList', ['list' => $this->todo->id])
        ->call('mountAction', 'editList', ['list' => $this->todo->id])
        ->assertActionNotMounted()
        ->call('mountAction', 'deleteList', ['list' => $this->todo->id])
        ->assertActionNotMounted();
});

it('lets admins change lists from the board', function () {
    $card = Card::factory()->for($this->todo, 'list')->create();
    actingAs(User::factory()->admin()->create());

    get('/')->assertSee(['Settings for To do', url('/lists')]);
    livewire(Board::class)
        ->callAction('editList', ['name' => 'Ready', 'color' => 'teal', 'is_finished' => true], ['list' => $this->todo->id])
        ->assertHasNoFormErrors()
        ->assertSee('Ready')
        ->callAction('deleteList', ['destination' => $this->review->id], ['list' => $this->todo->id])
        ->assertDontSee('Ready');

    expect($card->fresh()->list_id)->toBe($this->review->id)->and(BoardList::count())->toBe(1);
});

it('closes the settings of a list that someone else deleted', function (string $action) {
    actingAs(User::factory()->admin()->create());
    $board = livewire(Board::class)->mountAction($action, ['list' => $this->todo->id])->assertActionMounted($action);
    $this->todo->delete();

    $board->set('mountedActions.0.data.name', 'Typed')
        ->assertOk()
        ->assertActionNotMounted()
        ->assertNotified('That list is gone')
        ->call('$refresh')
        ->assertOk()
        ->call('mountAction', $action, ['list' => $this->todo->id])
        ->assertOk()
        ->assertActionNotMounted();
})->with(['editList', 'deleteList']);
