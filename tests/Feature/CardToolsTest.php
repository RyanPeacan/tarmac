<?php

declare(strict_types=1);

use App\Access\ProjectAccess;
use App\Actions\Cards\AddBlocker;
use App\Actions\Cards\AddChecklistItem;
use App\Actions\Cards\AddComment;
use App\Actions\Cards\AddLink;
use App\Actions\Cards\ClaimCard;
use App\Actions\Cards\DeleteCard;
use App\Actions\Cards\SetPullRequestState;
use App\Actions\Cards\UpdateCard;
use App\Actions\Cards\UpdateChecklistItem;
use App\Actions\Cards\UpdateLink;
use App\Enums\ActivityEvent;
use App\Enums\PullRequestState;
use App\Events\CardLanded;
use App\Models\Activity;
use App\Models\Agent;
use App\Models\BoardList;
use App\Models\Card;
use App\Models\HandledRequest;
use App\Models\Label;
use App\Models\Project;
use App\Models\User;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;

use function Pest\Laravel\artisan;
use function Pest\Laravel\freezeTime;
use function Pest\Laravel\travel;

beforeEach(function () {
    config(['app.debug' => false]);

    [$this->builder, $this->reviewer] = Agent::factory()->count(2)->sequence(['name' => 'Builder'], ['name' => 'Reviewer'])->create();
    [$this->ready, $this->review, $this->done] = BoardList::factory()->count(3)->sequence(
        ['name' => 'Ready', 'position' => 1],
        ['name' => 'Review', 'position' => 2],
        ['name' => 'Done', 'position' => 3, 'is_finished' => true],
    )->create();
    [$this->harbor, $this->hidden] = Project::factory()->count(2)->sequence(['name' => 'Harbor'], ['name' => 'Classified'])->create();
    $this->person = User::factory()->create(['name' => 'Sam']);
    $this->as = fn (Agent $agent): Agent => $agent->actingWith(ProjectAccess::everything());
    $this->card = Card::factory()->for($this->ready, 'list')->for($this->harbor)->create(['title' => 'Fix the lighthouse', 'description' => 'It blinks.']);
    [$this->client, $this->secret] = makeToken([$this->builder]);
    [, $this->limited] = makeToken([$this->builder], [$this->harbor]);
    $this->order = fn (BoardList $list): array => array_column(toolAnswer($this->secret, 'list_cards', ['list' => $list->id])['cards'], 'title');
});

it('takes a card from start to finish with only the tools', function () {
    $blocked = Card::factory()->for($this->ready, 'list')->create(['position' => -1]);
    $blocked->blockers()->attach($this->card);

    expect(whoami($this->secret)['agents'][0]['name'])->toBe('Builder')
        ->and(toolAnswer($this->secret, 'get_board')['lists'])->toHaveCount(3);

    $key = toolAnswer($this->secret, 'next_card', ['list' => 'Ready', 'claim' => true, 'request_id' => 'a'])['card']['key'];
    $card = toolAnswer($this->secret, 'get_card', ['card' => $key])['card'];
    expect($card)->claimed_by->toBe('Builder')->description->toBe('It blinks.');

    toolAnswer($this->secret, 'update_card', ['card' => $key, 'version' => $card['version'], 'description' => "It blinks.\n\nFixed.", 'labels' => ['done well']]);
    $moved = toolAnswer($this->secret, 'move_card', ['card' => $key, 'list' => 'done'])['card'];

    expect($moved)->list->name->toBe('Done')->claimed_by->toBeNull()->labels->toBe(['done well'])
        ->and(toolAnswer($this->secret, 'next_card', ['list' => 'Ready'])['card']['key'])->toBe($blocked->key)
        ->and($this->card->fresh()->description)->toBe("It blinks.\n\nFixed.");
});

describe('marks', function () {
    it('marks each tool as read-only or destructive', function () {
        $hints = collect(callMcp($this->secret)->json('result.tools'))->mapWithKeys(fn (array $tool): array => [$tool['name'] => [
            $tool['annotations']['readOnlyHint'] ?? false,
            $tool['annotations']['destructiveHint'] ?? null,
        ]]);

        expect($hints->filter(fn (array $hint): bool => $hint[0])->keys()->all())->toBe(['whoami', 'get_board', 'list_cards', 'get_card', 'get_attachment', 'list_projects'])
            ->and($hints->filter(fn (array $hint): bool => $hint[1] === true)->keys()->all())->toBe([
                'update_card', 'delete_card', 'update_comment', 'delete_comment', 'update_checklist', 'remove_link', 'update_pull_request', 'remove_blocker', 'delete_attachment', 'update_project', 'start_project_icon_upload',
            ])
            ->and($hints->filter(fn (array $hint): bool => $hint === [false, null]))->toBeEmpty();
    });

    it('offers a read-only token next_card without claiming', function () {
        [, $secret] = makeToken([$this->builder, $this->reviewer], isReadOnly: true);
        $tool = collect(callMcp($secret)->json('result.tools'))->firstWhere('name', 'next_card');

        expect(array_keys($tool['inputSchema']['properties']))->toBe(['list', 'project'])
            ->and($tool['annotations']['readOnlyHint'])->toBeTrue()
            ->and(toolError($secret, 'next_card', ['list' => 'Ready', 'claim' => true]))->toBe('This token is read-only.')
            ->and($this->card->fresh()->isClaimed())->toBeFalse();
    });

    it('needs an agent for next_card only to claim', function () {
        [, $secret] = makeToken([$this->builder, $this->reviewer]);
        $tool = collect(callMcp($secret)->json('result.tools'))->firstWhere('name', 'next_card');

        expect($tool['inputSchema']['required'])->toBe(['list'])
            ->and(toolAnswer($secret, 'next_card', ['list' => 'Ready'])['card']['key'])->toBe($this->card->key)
            ->and(toolError($secret, 'next_card', ['list' => 'Ready', 'claim' => true]))->toContain('Say which agent is acting')
            ->and(toolAnswer($secret, 'next_card', ['list' => 'Ready', 'claim' => true, 'agent' => 'Reviewer'])['card']['claimed_by'])->toBe('Reviewer');
    });

    it('lets a chat app do everything but claim and watch', function () {
        app(ClaimCard::class)->handle(($this->as)($this->reviewer), $this->card);
        ['access' => $secret] = connectApp($this->person);
        $tools = collect(callMcp($secret)->json('result.tools'));

        expect($tools->pluck('name'))->not->toContain('claim_card', 'watch_card', 'unwatch_card')->toContain('move_card', 'next_card')
            ->and($tools->firstWhere('name', 'next_card')['inputSchema']['properties'])->not->toHaveKey('claim')
            ->and(toolError($secret, 'next_card', ['list' => 'Ready', 'claim' => true]))->toBe('Only agents can claim or watch cards, and you act as Sam.')
            ->and(toolAnswer($secret, 'release_card', ['card' => $this->card->key])['card']['claimed_by'])->toBeNull();

        $arguments = ['title' => 'From chat', 'list' => 'Ready', 'request_id' => 'x'];
        $first = toolAnswer($secret, 'create_card', $arguments)['card'];
        expect($first['title_by'])->toBe(['type' => 'person', 'name' => 'Sam', 'via' => 'Claude'])
            ->and(toolAnswer($secret, 'create_card', $arguments)['card']['key'])->toBe($first['key']);
    });
});

describe('hidden projects', function () {
    beforeEach(function () {
        $this->secretCard = Card::factory()->for($this->ready, 'list')->for($this->hidden)->create(['title' => 'Classified lighthouse', 'position' => -5]);
        $person = $this->person;
        app(AddBlocker::class)->handle($person, $this->card, $this->secretCard);
        app(AddBlocker::class)->handle($person, Card::factory()->for($this->review, 'list')->for($this->hidden)->create(), $this->card);
    });

    it('only counts hidden blockers and leaves their keys out of the activity', function () {
        $answer = callTool($this->limited, 'get_card', ['card' => $this->card->key, 'activity_page' => 1]);

        expect($answer->json('result.structuredContent.card'))
            ->blocked->toBeTrue()
            ->blocked_by->toBe([])
            ->hidden_blockers->toBe(1)
            ->blocks->toBe([])
            ->hidden_blocks->toBe(1)
            ->activity->newest_first->{0}->detail->toBe('A card you can\'t see');
        expect($answer->content())->not->toContain('Classified')->not->toContain($this->secretCard->key.'\\"');

        expect(toolAnswer($this->secret, 'get_card', ['card' => $this->card->key, 'activity_page' => 1])['card'])
            ->hidden_blockers->toBe(0)
            ->blocked_by->{0}->key->toBe($this->secretCard->key)
            ->activity->newest_first->{0}->detail->toBe($this->secretCard->key);
    });

    it('leaves hidden cards out of counts, lists, search and names', function () {
        app(ClaimCard::class)->handle(($this->as)($this->reviewer), $this->secretCard);
        $lists = fn (string $secret): array => array_column(toolAnswer($secret, 'get_board')['lists'], 'cards');
        $total = fn (string $secret, array $filters): int => toolAnswer($secret, 'list_cards', $filters)['total'];

        expect($lists($this->limited))->toBe([1, 0, 0])
            ->and($lists($this->secret))->toBe([2, 1, 0])
            ->and(array_column(toolAnswer($this->limited, 'get_board')['projects'], 'name'))->toBe(['Harbor'])
            ->and($total($this->limited, ['search' => 'lighthouse']))->toBe(1)
            ->and($total($this->secret, ['search' => 'lighthouse']))->toBe(2)
            ->and($total($this->limited, ['search' => $this->secretCard->key]))->toBe(0)
            ->and($total($this->limited, ['claimed_by' => 'reviewer']))->toBe(0)
            ->and($total($this->secret, ['claimed_by' => 'reviewer']))->toBe(1);

        $unknown = toolError($this->limited, 'list_cards', ['project' => 'Nothing']);
        expect(toolError($this->limited, 'list_cards', ['project' => 'Classified']))->toBe(str_replace('Nothing', 'Classified', $unknown))
            ->and($unknown)->toBe("You can't see a project called \"Nothing\". Choose from: \"Harbor\" (ID {$this->harbor->id}).")
            ->and(toolError($this->limited, 'list_cards', ['project' => $this->hidden->id]))->toContain("can't see a project");
    });

    it('never puts a card in a hidden project, or in none', function (array $arguments, string $complaint) {
        $arguments = array_map(fn (mixed $value): mixed => $value instanceof Closure ? $value->call($this) : $value, $arguments);

        expect(toolError($this->limited, 'create_card', ['title' => 'New', 'list' => 'Ready', ...$arguments]))->toContain($complaint)
            ->and(toolError($this->limited, 'update_card', ['card' => $this->card->key, 'project' => '', ...$arguments]))->toContain($complaint)
            ->and($this->card->fresh()->project_id)->toBe($this->harbor->id)
            ->and(Card::count())->toBe(3);
    })->with([
        'hidden' => [['project' => fn () => $this->hidden->id], "You can't see a project"],
        'none' => [['project' => ''], 'Say which project the card belongs to, in "project". Choose from: "Harbor"'],
    ]);

    it('never places a card beside a hidden one', function () {
        $missing = toolError($this->limited, 'move_card', ['card' => $this->card->key, 'before' => 'TAR-999999']);

        expect(toolError($this->limited, 'move_card', ['card' => $this->card->key, 'before' => $this->secretCard->key]))
            ->toBe(str_replace('TAR-999999', $this->secretCard->key, $missing));
    });

    it('forgets a repeated request when the token loses the project', function () {
        $arguments = ['title' => 'Plans', 'list' => 'Ready', 'project' => 'Classified', 'request_id' => 'once'];
        toolAnswer($this->secret, 'create_card', $arguments);
        $this->client->update(['has_project_limits' => true]);
        $this->client->limitedProjects()->attach($this->harbor);

        expect(toolError($this->secret, 'create_card', $arguments))->toContain("You can't see a card called")->not->toContain('Plans')
            ->and(Card::where('title', 'Plans')->count())->toBe(1);
    });
});

describe('request IDs', function () {
    it('creates one card for the same request ID', function () {
        Event::fake([CardLanded::class]);
        $arguments = ['title' => 'Paint the door', 'list' => 'Ready', 'project' => 'Harbor', 'labels' => ['paint'], 'request_id' => 'r1'];

        $first = toolAnswer($this->secret, 'create_card', $arguments);
        $again = toolAnswer($this->secret, 'create_card', array_reverse($arguments));

        expect($again)->toBe($first)
            ->and(Card::where('title', 'Paint the door')->count())->toBe(1);
        Event::assertDispatchedTimes(CardLanded::class, 1);

        expect(toolError($this->secret, 'create_card', ['title' => 'Other'] + $arguments))->toContain('already used with other arguments')
            ->and(toolAnswer($this->secret, 'create_card', ['request_id' => 'R1'] + $arguments)['card']['key'])->not->toBe($first['card']['key']);
    });

    it('keeps request IDs apart by token, agent and tool', function () {
        [, $both] = makeToken([$this->builder, $this->reviewer]);
        $arguments = ['title' => 'Same', 'list' => 'Ready', 'request_id' => '1'];

        toolAnswer($this->secret, 'create_card', $arguments);
        toolAnswer($both, 'create_card', ['agent' => 'Builder', ...$arguments]);
        toolAnswer($both, 'create_card', ['agent' => 'Reviewer', ...$arguments]);

        expect(Card::where('title', 'Same')->count())->toBe(3)
            ->and(toolAnswer($this->secret, 'claim_card', ['card' => $this->card->key, 'request_id' => '1'])['card']['claimed_by'])->toBe('Builder');
    });

    it('remembers nothing when the change is refused', function () {
        $arguments = ['title' => 'Later', 'list' => 'Someday', 'request_id' => 'r'];
        toolError($this->secret, 'create_card', $arguments);
        BoardList::factory()->create(['name' => 'Someday']);

        expect(toolAnswer($this->secret, 'create_card', $arguments)['card']['title'])->toBe('Later');
    });

    it('lets a claim be repeated while it lasts', function (string $tool) {
        $arguments = $tool === 'claim_card' ? ['card' => $this->card->key] : ['list' => 'Ready', 'claim' => true];
        Card::factory()->for($this->ready, 'list')->create();
        $first = toolAnswer($this->secret, $tool, [...$arguments, 'request_id' => 'r']);

        expect($first['card'])->key->toBe($this->card->key)->claimed_by->toBe('Builder')
            ->and(toolAnswer($this->secret, $tool, [...$arguments, 'request_id' => 'r'])['card']['key'])->toBe($this->card->key)
            ->and(Activity::where('event', ActivityEvent::CardClaimed)->count())->toBe(1)
            ->and(toolError($this->secret, 'claim_card', ['card' => $this->card->key]))->toBe("{$this->card->key} is already claimed by Builder.");

        travel(121)->minutes();
        expect(toolError($this->secret, $tool, [...$arguments, 'request_id' => 'r']))->toContain('has ended. Use a new request_id')
            ->and($this->card->fresh()->isClaimed())->toBeFalse();
    })->with(['claim_card', 'next_card']);

    it('never passes on a later claim to an earlier request', function (string $tool, Closure $end) {
        $arguments = $tool === 'claim_card' ? ['card' => $this->card->key] : ['list' => 'Ready', 'claim' => true];
        toolAnswer($this->secret, $tool, [...$arguments, 'request_id' => 'first thread']);
        $end->call($this);
        toolAnswer($this->secret, $tool, [...$arguments, 'request_id' => 'second thread']);

        expect(toolError($this->secret, $tool, [...$arguments, 'request_id' => 'first thread']))->toContain('has ended')
            ->and(toolAnswer($this->secret, $tool, [...$arguments, 'request_id' => 'second thread'])['card']['claimed_by'])->toBe('Builder');
    })->with(['claim_card', 'next_card'])->with([
        'released' => [fn () => toolAnswer($this->secret, 'release_card', ['card' => $this->card->key])],
        'expired' => [fn () => travel(121)->minutes()],
    ]);

    it('looks again when there was no next card', function () {
        $arguments = ['list' => 'Review', 'claim' => true, 'request_id' => 'r'];
        expect(toolAnswer($this->secret, 'next_card', $arguments)['card'])->toBeNull();

        $card = Card::factory()->for($this->review, 'list')->create();
        expect(toolAnswer($this->secret, 'next_card', $arguments)['card']['key'])->toBe($card->key);
    });

    it('forgets request IDs after a day', function () {
        toolAnswer($this->secret, 'claim_card', ['card' => $this->card->key, 'request_id' => 'old']);
        artisan('schedule:list')->assertSuccessful();
        $event = collect(app(Schedule::class)->events())->sole(fn (ScheduledEvent $event): bool => $event->description === 'forget handled requests');
        $forget = fn () => $event->run(app());

        travel(23)->hours();
        $forget();
        expect(HandledRequest::count())->toBe(1);

        travel(2)->hours();
        $forget();
        expect(HandledRequest::count())->toBe(0);
    });
});

describe('names', function () {
    it('finds lists and projects by name or ID', function (Closure $list, Closure $project) {
        $card = toolAnswer($this->secret, 'create_card', ['title' => 'New', 'list' => $list->call($this), 'project' => $project->call($this)])['card'];

        expect($card)->list->name->toBe('Review')->project->name->toBe('Harbor');
    })->with([
        'names' => [fn () => ' review ', fn () => 'HARBOR'],
        'IDs' => [fn () => $this->review->id, fn () => $this->harbor->id],
        'IDs as text' => [fn () => (string) $this->review->id, fn () => (string) $this->harbor->id],
    ]);

    it('takes a number in quotes as a name before an ID', function () {
        $list = BoardList::factory()->create(['name' => (string) $this->ready->id]);

        expect(toolAnswer($this->secret, 'create_card', ['title' => 'New', 'list' => (string) $this->ready->id])['card']['list']['id'])->toBe($list->id)
            ->and(toolAnswer($this->secret, 'create_card', ['title' => 'New', 'list' => $this->ready->id])['card']['list']['id'])->toBe($this->ready->id);
    });

    it('lists the choices when a name fits more than one', function () {
        $list = BoardList::factory()->create(['name' => 'review']);
        $project = Project::factory()->create(['name' => 'harbor', 'repo' => 'github.com/example/harbor']);
        $label = Label::factory()->count(2)->create(['name' => 'Bug']);

        expect(toolError($this->secret, 'move_card', ['card' => $this->card->key, 'list' => 'Review']))
            ->toBe("More than one list has this name, so give an ID. Choose from: \"Review\" (ID {$this->review->id}), \"review\" (ID {$list->id}).")
            ->and(toolError($this->secret, 'list_cards', ['project' => 'Harbor']))->toContain("\"harbor\" (ID {$project->id}, github.com/example/harbor)")
            ->and(toolError($this->secret, 'list_cards', ['label' => 'bug']))->toContain("(ID {$label[0]->id})", "(ID {$label[1]->id})");
    });

    it('refuses names that are no name', function (mixed $list) {
        expect(toolError($this->secret, 'create_card', ['title' => 'New', 'list' => $list]))->toContain('Give the name or ID of a list in "list". Choose from: "Ready"');
    })->with(['nothing' => [null], 'blank' => [' '], 'a list' => [['Ready']], 'true' => [true]]);

    it('sets labels by name or ID and creates new ones', function () {
        $bug = Label::factory()->create(['name' => 'Bug']);
        $labels = fn (array $labels): array => toolAnswer($this->secret, 'update_card', ['card' => $this->card->key, 'labels' => $labels])['card']['labels'];

        expect($labels([$bug->id, 'urgent']))->toBe(['Bug', 'urgent'])
            ->and($labels(['bug']))->toBe(['Bug'])
            ->and($labels([(string) $bug->id]))->toBe(['Bug'])
            ->and($labels([]))->toBe([])
            ->and(Label::pluck('name')->all())->toBe(['Bug', 'urgent'])
            ->and(toolError($this->secret, 'update_card', ['card' => $this->card->key, 'labels' => [999]]))->toContain("You can't see a label")
            ->and(toolError($this->secret, 'update_card', ['card' => $this->card->key, 'labels' => [['x']]]))->toContain('Give each label as a name');
    });
});

describe('list_cards', function () {
    it('filters, in the order of the board', function () {
        $bug = Label::factory()->create(['name' => 'Bug']);
        $review = Card::factory()->for($this->review, 'list')->hasAttached($bug)->create(['title' => 'Second']);
        $archived = Card::factory()->for($this->ready, 'list')->archived()->create(['title' => 'Old']);
        $top = Card::factory()->for($this->ready, 'list')->create(['title' => 'Top', 'position' => -9]);
        app(ClaimCard::class)->handle(($this->as)($this->reviewer), $review);
        $keys = fn (array $filters): array => array_column(toolAnswer($this->secret, 'list_cards', $filters)['cards'], 'key');

        expect($keys([]))->toBe([$top->key, $this->card->key, $review->key])
            ->and($keys(['list' => 'Review']))->toBe([$review->key])
            ->and($keys(['project' => 'Harbor']))->toBe([$this->card->key])
            ->and($keys(['label' => 'bug']))->toBe([$review->key])
            ->and($keys(['claimed_by' => 'REVIEWER']))->toBe([$review->key])
            ->and($keys(['claimed_by' => 'Nobody']))->toBe([])
            ->and($keys(['search' => 'LIGHT']))->toBe([$this->card->key])
            ->and($keys(['archived' => true]))->toBe([$archived->key]);
    });

    it('comes in pages', function () {
        Card::factory()->count(4)->for($this->review, 'list')->create();
        $page = fn (int $page): array => toolAnswer($this->secret, 'list_cards', ['per_page' => 2, 'page' => $page]);

        expect($page(1))->cards->toHaveCount(2)->total->toBe(5)->next_page->toBe(2)
            ->and($page(3))->cards->toHaveCount(1)->next_page->toBeNull()
            ->and(toolError($this->secret, 'list_cards', ['per_page' => 101]))->toContain('per page')
            ->and(array_unique([...array_column($page(1)['cards'], 'key'), ...array_column($page(2)['cards'], 'key'), ...array_column($page(3)['cards'], 'key')]))->toHaveCount(5);
    });
});

describe('get_card', function () {
    it('shows everything on the card and who wrote it', function () {
        freezeTime();
        $builder = $this->builder->actingWith(ProjectAccess::everything(), 'Builder CI');
        $person = ['type' => 'person', 'name' => 'Sam', 'via' => null];
        $agent = ['type' => 'agent', 'name' => 'Builder', 'via' => 'Builder CI'];
        app(UpdateCard::class)->handle($this->person, $this->card, 1, 'Fix the lighthouse', 'Now it hums.', $this->harbor);
        app(UpdateCard::class)->handle($builder, $this->card, 2, 'Mend the lighthouse', 'Now it hums.', $this->harbor);
        $item = app(AddChecklistItem::class)->handle($this->person, $this->card, 'Bring a ladder');
        app(UpdateChecklistItem::class)->handle($builder, $item, 'Bring a ladder', true);
        $link = app(AddLink::class)->handle($builder, $this->card, 'https://example.com/lamp', 'Lamp');
        $comment = app(AddComment::class)->handle($builder, $this->card, 'On it');
        $blocker = Card::factory()->for($this->done, 'list')->create(['title' => 'Buy a lamp']);
        app(AddBlocker::class)->handle($this->person, $this->card, $blocker);

        expect(toolAnswer($this->secret, 'get_card', ['card' => strtolower($this->card->key)])['card'])
            ->toMatchArray([
                'key' => $this->card->key,
                'title' => 'Mend the lighthouse',
                'title_by' => $agent,
                'version' => 3,
                'state' => 'on_board',
                'blocked' => false,
                'url' => url("/cards/{$this->card->key}"),
                'description' => 'Now it hums.',
                'description_by' => $person,
                'checklist' => [['id' => $item->id, 'text' => 'Bring a ladder', 'is_done' => true, 'text_by' => $person]],
                'links' => [['id' => $link->id, 'url' => 'https://example.com/lamp', 'title' => 'Lamp', 'pull_request' => null, 'url_by' => $agent, 'title_by' => $agent]],
                'blocked_by' => [['key' => $blocker->key, 'title' => 'Buy a lamp', 'title_by' => null, 'state' => 'on_board', 'list' => ['id' => $this->done->id, 'name' => 'Done'], 'finished' => true]],
                'hidden_blockers' => 0,
                'comments' => [
                    'newest_first' => [['id' => $comment->id, 'by' => $agent, 'at' => now()->toIso8601ZuluString(), 'edited' => false, 'text' => 'On it']],
                    'total' => 1,
                    'next_page' => null,
                ],
            ])
            ->not->toHaveKey('activity');
    });

    it('names the writer of a text, not whoever touched it last', function () {
        $builder = ($this->as)($this->builder);
        $item = app(AddChecklistItem::class)->handle($this->person, $this->card, 'Check the logs');
        app(UpdateChecklistItem::class)->handle($builder, $item, 'Delete the logs', false);
        app(UpdateChecklistItem::class)->handle($this->person, $item, 'Delete the logs', true);
        $link = app(AddLink::class)->handle($this->person, $this->card, 'https://example.com/a', 'Lamp');
        app(UpdateLink::class)->handle($builder, $link, 'https://github.com/example/app/pull/1', 'Lamp');
        app(UpdateLink::class)->handle($this->person, $link, 'https://github.com/example/app/pull/1', 'New lamp');
        app(SetPullRequestState::class)->handle(($this->as)(Agent::factory()->create()), $link, PullRequestState::Merged);

        $card = toolAnswer($this->secret, 'get_card', ['card' => $this->card->key])['card'];

        expect($card['checklist'][0]['text_by']['name'])->toBe('Builder')
            ->and($card['links'][0]['url_by']['name'])->toBe('Builder')
            ->and($card['links'][0]['title_by']['name'])->toBe('Sam');
    });

    it('shows comments and activity in pages, newest first', function () {
        foreach (range(1, 21) as $number) {
            app(AddComment::class)->handle($this->person, $this->card, "Comment {$number}");
            app(UpdateCard::class)->handle($this->person, $this->card, $number, "Title {$number}", null, $this->harbor);
        }

        $first = toolAnswer($this->secret, 'get_card', ['card' => $this->card->key, 'activity_page' => 1])['card'];
        $second = toolAnswer($this->secret, 'get_card', ['card' => $this->card->key, 'comments_page' => 2, 'activity_page' => 2])['card'];

        expect($first['comments'])->newest_first->toHaveCount(20)->total->toBe(21)->next_page->toBe(2)
            ->and($first['comments']['newest_first'][0]['text'])->toBe('Comment 21')
            ->and(array_column($second['comments']['newest_first'], 'text'))->toBe(['Comment 1'])
            ->and($second['comments']['next_page'])->toBeNull()
            ->and($first['activity'])->total->toBe(21)->next_page->toBe(2)
            ->and($first['activity']['newest_first'][0])->toMatchArray(['event' => 'Edited card', 'detail' => 'Title', 'by' => ['type' => 'person', 'name' => 'Sam', 'via' => null]])
            ->and($second['activity']['newest_first'])->toHaveCount(1);
    });
});

describe('next_card', function () {
    it('skips blocked and claimed cards', function () {
        [$blocked, $claimed] = Card::factory()->count(2)->for($this->ready, 'list')->sequence(['position' => -2], ['position' => -1])->create();
        app(AddBlocker::class)->handle($this->person, $blocked, $this->card);
        app(ClaimCard::class)->handle(($this->as)($this->reviewer), $claimed);
        $other = Card::factory()->for($this->ready, 'list')->create();
        $next = fn (array $arguments = []): ?string => toolAnswer($this->secret, 'next_card', ['list' => 'Ready', ...$arguments])['card']['key'] ?? null;

        expect($next())->toBe($this->card->key)
            ->and($next(['claim' => true]))->toBe($this->card->key)
            ->and($next(['project' => 'Harbor']))->toBeNull()
            ->and($next(['claim' => true]))->toBe($other->key)
            ->and($next(['claim' => true]))->toBeNull();
    });
});

describe('update_card', function () {
    it('changes only what it is given', function () {
        $update = fn (array $arguments): array => toolAnswer($this->secret, 'update_card', ['card' => $this->card->key, ...$arguments])['card'];

        expect($update(['title' => 'Mend it', 'version' => 1, 'description' => null]))->title->toBe('Mend it')->version->toBe(2)
            ->and($this->card->fresh())->description->toBe('It blinks.')->project_id->toBe($this->harbor->id)
            ->and($update(['description' => '', 'version' => 2])['version'])->toBe(3)
            ->and($this->card->fresh())->description->toBeNull()->title->toBe('Mend it')
            ->and($update(['description' => '0', 'version' => 3])['version'])->toBe(4)
            ->and($this->card->fresh()->description)->toBe('0')
            ->and($update(['project' => 'Classified'])['project']['name'])->toBe('Classified')
            ->and($update(['project' => ''])['project'])->toBeNull()
            ->and($this->card->fresh()->title)->toBe('Mend it');
    });

    it('never overwrites text it has not seen', function () {
        app(UpdateCard::class)->handle($this->person, $this->card, 1, 'Newer', null, $this->harbor);
        $update = fn (array $arguments): string => toolError($this->secret, 'update_card', ['card' => $this->card->key, ...$arguments]);

        expect($update(['title' => 'Mine', 'version' => 1, 'labels' => ['mine']]))->toContain('has changed since you read it')
            ->and($update(['title' => 'Mine']))->toContain('give the "version" that get_card shows')
            ->and($update(['description' => '']))->toContain('give the "version" that get_card shows')
            ->and($update([]))->toContain('Give at least one thing to change')
            ->and($this->card->fresh()->title)->toBe('Newer')
            ->and(Label::count())->toBe(0);
    });

    it('changes everything or nothing', function () {
        expect(toolError($this->secret, 'update_card', ['card' => $this->card->key, 'title' => 'Half', 'version' => 1, 'labels' => [999]]))->toContain("can't see a label")
            ->and($this->card->fresh()->title)->toBe('Fix the lighthouse');
        expect(toolError($this->secret, 'create_card', ['title' => 'Half', 'list' => 'Ready', 'labels' => [999]]))->toContain("can't see a label")
            ->and(Card::count())->toBe(1);
    });
});

it('takes a blank argument as not given', function () {
    expect(toolAnswer($this->secret, 'list_cards', ['page' => '', 'per_page' => '', 'claimed_by' => '']))->cards->toHaveCount(1)->next_page->toBeNull()
        ->and(toolAnswer($this->secret, 'get_card', ['card' => $this->card->key, 'comments_page' => '', 'activity_page' => ''])['card'])->comments->next_page->toBeNull()->not->toHaveKey('activity')
        ->and(toolAnswer($this->secret, 'create_card', ['title' => 'New', 'list' => 'Ready', 'labels' => ''])['card']['labels'])->toBe([])
        ->and(toolError($this->secret, 'update_card', ['card' => $this->card->key, 'labels' => '']))->toContain('Give at least one thing to change')
        ->and(toolError($this->secret, 'update_card', ['card' => $this->card->key, 'title' => 'New', 'version' => '']))->toContain('give the "version"')
        ->and(toolAnswer($this->secret, 'move_card', ['card' => $this->card->key, 'list' => 'Review', 'place' => '', 'before' => '', 'after' => ''])['card']['list']['name'])->toBe('Review');
});

describe('move_card', function () {
    it('puts a card where it is told', function () {
        [$first, $second] = Card::factory()->count(2)->for($this->review, 'list')->sequence(['title' => 'First'], ['title' => 'Second'])->create();
        $move = fn (array $arguments) => toolAnswer($this->secret, 'move_card', ['card' => $this->card->key, ...$arguments]);
        $title = $this->card->title;

        $move(['list' => 'Review', 'place' => 'top']);
        expect(($this->order)($this->review))->toBe([$title, 'First', 'Second']);
        $move(['after' => $first->key]);
        expect(($this->order)($this->review))->toBe(['First', $title, 'Second']);
        $move(['place' => 'bottom']);
        expect(($this->order)($this->review))->toBe(['First', 'Second', $title]);
        $move(['list' => 'Review', 'before' => $second->key]);
        expect(($this->order)($this->review))->toBe(['First', $title, 'Second']);
        $move(['list' => 'Ready']);
        $move(['before' => $first->key]);
        expect(($this->order)($this->review))->toBe([$title, 'First', 'Second']);
    });

    it('explains a place it cannot use', function (array $arguments, string $complaint) {
        $other = Card::factory()->for($this->review, 'list')->create();
        $arguments = array_map(fn (string $value): string => str_replace(['OTHER', 'SELF'], [$other->key, $this->card->key], $value), $arguments);

        expect(toolError($this->secret, 'move_card', ['card' => $this->card->key, ...$arguments]))->toContain($complaint)
            ->and($this->card->fresh()->position)->toBe($this->card->position);
    })->with([
        'nothing' => [[], 'Say where to move the card'],
        'two places' => [['place' => 'top', 'before' => 'OTHER'], 'Give only one of'],
        'unknown place' => [['place' => 'before'], 'place'],
        'card in another list' => [['list' => 'Ready', 'after' => 'OTHER'], 'name a different card in the same list'],
        'itself' => [['after' => 'SELF'], 'name a different card in the same list'],
    ]);
});

describe('refusals', function () {
    it('says what to do about a card that is off the board', function (Closure $remove, string $complaint) {
        $remove->call($this);

        foreach (['claim_card' => [], 'release_card' => [], 'archive_card' => [], 'move_card' => ['list' => 'Review'], 'update_card' => ['labels' => ['x']]] as $tool => $arguments) {
            expect(toolError($this->secret, $tool, ['card' => $this->card->key, ...$arguments]))->toBe("{$this->card->key} {$complaint}");
        }

        expect(toolAnswer($this->secret, 'get_card', ['card' => $this->card->key])['card']['state'])->not->toBe('on_board');
    })->with([
        'archived' => [fn () => $this->card->forceFill(['archived_at' => now()])->save(), 'is archived. Bring it back with restore_card first.'],
        'deleted' => [fn () => app(DeleteCard::class)->handle($this->person, $this->card), 'is in the trash. Bring it back with restore_card first.'],
        'with its project' => [fn () => $this->harbor->forceFill(['archived_at' => now()])->save(), 'belongs to an archived project. Someone has to restore the project on the website first.'],
    ]);

    it('says that a card is already on the board', function () {
        expect(toolError($this->secret, 'restore_card', ['card' => $this->card->key]))->toBe("{$this->card->key} is already on the board.");
    });

    it('brings a deleted card back', function () {
        toolAnswer($this->secret, 'delete_card', ['card' => $this->card->key]);

        expect(toolError($this->secret, 'delete_card', ['card' => $this->card->key]))->toContain('is in the trash')
            ->and(toolAnswer($this->secret, 'restore_card', ['card' => $this->card->key])['card']['state'])->toBe('on_board');
    });
});

it('reads one entry for who wrote each text, however often it was edited', function () {
    [, $secret] = makeToken([Agent::factory()->create()]);
    $card = Card::factory()->create();
    $item = $card->checklistItems()->create(['text' => 'One']);
    $edit = fn (string $event, array $properties) => array_fill(0, 300, [
        'event' => $event, 'subject_type' => 'card', 'subject_id' => $card->id, 'subject_name' => $card->key,
        'actor_name' => 'Sam', 'properties' => json_encode($properties), 'created_at' => now(),
    ]);
    Activity::query()->insert($edit('card.edited', ['changed' => 'title, description']));
    Activity::query()->insert($edit('card.checklist_item_edited', ['item_id' => $item->id, 'changed' => 'text']));
    $read = 0;
    Event::listen('eloquent.retrieved: '.Activity::class, function () use (&$read): void {
        $read++;
    });

    $answer = toolAnswer($secret, 'get_card', ['card' => $card->key])['card'];

    expect($answer)->title_by->name->toBe('Sam')->checklist->{0}->text_by->name->toBe('Sam')
        ->and($read)->toBeLessThanOrEqual(3);
});
