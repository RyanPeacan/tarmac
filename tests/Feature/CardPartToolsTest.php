<?php

declare(strict_types=1);

use App\Access\ProjectAccess;
use App\Actions\Cards\AddBlocker;
use App\Actions\Cards\AddChecklistItem;
use App\Actions\Cards\AddComment;
use App\Actions\Cards\AddLink;
use App\Actions\Cards\ClaimCard;
use App\Actions\Cards\DeleteCard;
use App\Actions\Cards\UpdateComment;
use App\Enums\ActivityEvent;
use App\Models\Activity;
use App\Models\Agent;
use App\Models\BoardList;
use App\Models\Card;
use App\Models\Comment;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\DB;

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
    [$this->card, $this->other] = Card::factory()->count(2)->for($this->ready, 'list')->for($this->harbor)->create();
    [, $this->secret] = makeToken([$this->builder]);
    [, $this->shared] = makeToken([$this->builder, $this->reviewer]);
    [, $this->limited] = makeToken([$this->builder], [$this->harbor]);
    $this->on = fn (array $arguments = [], ?Card $card = null): array => ['card' => ($card ?? $this->card)->key, ...$arguments];
});

it('takes a card from building to review and back, with a discussion in the comments', function () {
    $builder = fn (string $tool, array $arguments): array => toolAnswer($this->shared, $tool, ['agent' => 'Builder', ...$arguments]);
    $reviewer = fn (string $tool, array $arguments): array => toolAnswer($this->shared, $tool, ['agent' => 'Reviewer', ...$arguments]);
    $texts = fn (string $key): array => array_map(
        fn (array $comment): string => "{$comment['by']['name']}: {$comment['text']}",
        toolAnswer($this->shared, 'get_card', ['card' => $key])['card']['comments']['newest_first'],
    );

    $key = $builder('next_card', ['list' => 'Ready', 'claim' => true])['card']['key'];
    $items = $builder('update_checklist', ['card' => $key, 'add' => ['Write it', 'Test it']])['checklist'];
    $builder('update_checklist', ['card' => $key, 'edit' => [['id' => $items[0]['id'], 'is_done' => true]]]);
    $builder('add_link', ['card' => $key, 'url' => 'https://example.com/pull/1', 'title' => 'Pull request']);
    $builder('add_comment', ['card' => $key, 'text' => 'Ready to look at.']);
    $builder('move_card', ['card' => $key, 'list' => 'Review']);

    expect($reviewer('next_card', ['list' => 'Review', 'claim' => true])['card']['key'])->toBe($key);
    $builder('add_comment', ['card' => $key, 'text' => 'I forgot the tests.']);
    expect($texts($key))->toBe(['Builder: I forgot the tests.', 'Builder: Ready to look at.']);
    $reviewer('add_comment', ['card' => $key, 'text' => 'Please add them.']);
    $reviewer('move_card', ['card' => $key, 'list' => 'Ready']);

    $builder('claim_card', ['card' => $key]);
    $builder('update_checklist', ['card' => $key, 'edit' => [['id' => $items[1]['id'], 'is_done' => true]]]);
    $builder('add_comment', ['card' => $key, 'text' => 'Added.']);
    $builder('move_card', ['card' => $key, 'list' => 'Review']);
    $reviewer('claim_card', ['card' => $key]);
    $reviewer('add_comment', ['card' => $key, 'text' => 'Good.']);

    expect($reviewer('move_card', ['card' => $key, 'list' => 'Done'])['card']['list']['name'])->toBe('Done')
        ->and($texts($key))->toBe(['Reviewer: Good.', 'Builder: Added.', 'Reviewer: Please add them.', 'Builder: I forgot the tests.', 'Builder: Ready to look at.'])
        ->and(array_column(toolAnswer($this->shared, 'get_card', ['card' => $key])['card']['checklist'], 'is_done'))->toBe([true, true]);
});

describe('comments', function () {
    it('lets an agent change only its own, also when a token speaks for both', function (string $tool, array $arguments) {
        $own = toolAnswer($this->shared, 'add_comment', ($this->on)(['agent' => 'Builder', 'text' => 'Mine']))['comment'];
        $persons = app(AddComment::class)->handle($this->person, $this->card, 'Sam was here');
        $arguments = ($this->on)([...$arguments, 'comment' => $own['id']]);

        expect($own['by'])->toBe(['type' => 'agent', 'name' => 'Builder', 'via' => 'Builder CI'])
            ->and(toolError($this->shared, $tool, ['agent' => 'Reviewer', ...$arguments]))->toBe('You can only edit or delete your own comments.')
            ->and(toolError($this->shared, $tool, ['agent' => 'Builder', ...$arguments, 'comment' => $persons->id]))->toBe('You can only edit or delete your own comments.')
            ->and(Comment::pluck('body')->all())->toBe(['Mine', 'Sam was here']);

        toolAnswer($this->secret, $tool, $arguments);
        expect(Comment::pluck('body')->all())->not->toContain('Mine')->toContain('Sam was here');
    })->with([['update_comment', ['text' => 'Better']], ['delete_comment', []]]);

    it('lets a chat app change only those of its person', function () {
        ['access' => $app] = connectApp($this->person);
        $persons = app(AddComment::class)->handle($this->person, $this->card, 'From the website');
        $agents = app(AddComment::class)->handle($this->builder->actingWith(ProjectAccess::everything()), $this->card, 'From an agent');

        expect(toolAnswer($app, 'update_comment', ($this->on)(['comment' => $persons->id, 'text' => 'Edited']))['comment'])->text->toBe('Edited')->by->toBe(['type' => 'person', 'name' => 'Sam', 'via' => 'Claude'])
            ->and(toolError($app, 'delete_comment', ($this->on)(['comment' => $agents->id])))->toContain('your own comments')
            ->and(toolAnswer($app, 'add_comment', ($this->on)(['text' => 'Hi']))['comment']['by'])->toBe(['type' => 'person', 'name' => 'Sam', 'via' => 'Claude']);
    });

    it('show through what the current text was written', function () {
        ['access' => $app] = connectApp($this->person);
        $comment = toolAnswer($app, 'add_comment', ($this->on)(['text' => 'From the app']))['comment'];
        $via = fn (): ?string => toolAnswer($this->secret, 'get_card', ($this->on)())['card']['comments']['newest_first'][0]['by']['via'];

        app(UpdateComment::class)->handle($this->person, Comment::find($comment['id']), 'From the app');
        expect($via())->toBe('Claude');
        app(UpdateComment::class)->handle($this->person, Comment::find($comment['id']), 'From the website');
        expect($via())->toBeNull();
    });

    it('are refused on a card that is off the board', function () {
        $comment = toolAnswer($this->secret, 'add_comment', ($this->on)(['text' => 'Mine']))['comment'];
        app(DeleteCard::class)->handle($this->person, $this->card);

        foreach (['add_comment' => ['text' => 'x'], 'update_comment' => ['comment' => $comment['id'], 'text' => 'x'], 'delete_comment' => ['comment' => $comment['id']]] as $tool => $arguments) {
            expect(toolError($this->secret, $tool, ($this->on)($arguments)))->toBe("{$this->card->key} is in the trash. Bring it back with restore_card first.");
        }
    });
});

it('gives the ID of something on another card the same answer as one that does not exist', function () {
    $secretCard = Card::factory()->for($this->ready, 'list')->for($this->hidden)->create();
    $comment = app(AddComment::class)->handle($this->person, $secretCard, 'Secret');
    $link = app(AddLink::class)->handle($this->person, $secretCard, 'https://example.com/secret');
    $item = app(AddChecklistItem::class)->handle($this->person, $secretCard, 'Secret');
    $calls = fn (int $comment, int $link, int $item): array => array_map(fn (array $call): string => preg_replace('/ID \d+/', 'ID ?', toolError($this->limited, $call[0], ($this->on)($call[1]))), [
        ['update_comment', ['comment' => $comment, 'text' => 'x']],
        ['delete_comment', ['comment' => $comment]],
        ['remove_link', ['link' => $link]],
        ['update_pull_request', ['link' => $link, 'state' => 'merged']],
        ['update_checklist', ['remove' => [$item]]],
        ['update_checklist', ['edit' => [['id' => $item, 'text' => 'x']]]],
    ]);

    expect($calls($comment->id, $link->id, $item->id))
        ->toBe($calls(999999, 999999, 999999))
        ->each->toContain("{$this->card->key} has no ");
});

describe('update_pull_request', function () {
    it('marks a pull request and gives its state with each link', function () {
        toolAnswer($this->secret, 'add_link', ($this->on)(['url' => 'https://example.com/a']));
        $added = toolAnswer($this->secret, 'add_link', ($this->on)(['url' => 'https://github.com/example/app/pull/1']))['links'];
        expect(array_column($added, 'pull_request'))->toBe([null, ['state' => 'open']]);

        foreach (['merged', 'closed', 'open', 'merged'] as $state) {
            $links = toolAnswer($this->secret, 'update_pull_request', ($this->on)(['link' => $added[1]['id'], 'state' => $state]))['links'];
            expect(array_column($links, 'pull_request'))->toBe([null, ['state' => $state]])
                ->and(toolAnswer($this->secret, 'get_card', ($this->on)())['card']['links'])->toBe($links);
        }

        expect(toolAnswer($this->secret, 'remove_link', ($this->on)(['link' => $added[0]['id']]))['links'])->toBe([$links[1]]);
    });

    it('refuses other links and other states', function (mixed $state) {
        $link = app(AddLink::class)->handle($this->person, $this->card, 'https://example.com/pull/1');

        expect(toolError($this->secret, 'update_pull_request', ($this->on)(['link' => $link->id, 'state' => 'merged'])))->toContain('isn\'t a pull request on GitHub or Bitbucket')
            ->and(toolError($this->secret, 'update_pull_request', ($this->on)(['link' => $link->id, 'state' => $state])))->toContain('open, merged or closed')
            ->and($link->fresh()->pull_request_state)->toBeNull();
    })->with(['draft', 'Merged', '', null, [['merged']]]);
});

describe('update_checklist', function () {
    beforeEach(function () {
        $this->items = toolAnswer($this->secret, 'update_checklist', ($this->on)(['add' => ['One', ' Two ', 'Three']]))['checklist'];
        $this->texts = fn (): array => $this->card->checklistItems()->orderBy('id')->pluck('is_done', 'text')->all();
    });

    it('adds, edits, ticks and removes in one step', function () {
        $answer = toolAnswer($this->secret, 'update_checklist', ($this->on)([
            'edit' => [['id' => $this->items[0]['id'], 'is_done' => true], ['id' => $this->items[1]['id'], 'text' => '2']],
            'remove' => [$this->items[2]['id']],
            'add' => ['Four'],
        ]));

        expect(($this->texts)())->toBe(['One' => true, '2' => false, 'Four' => false])
            ->and(array_column($answer['checklist'], 'text'))->toBe(['One', '2', 'Four'])
            ->and($answer['checklist'][0]['text_by']['name'])->toBe('Builder');
    });

    it('takes a blank argument as not given', function () {
        toolAnswer($this->secret, 'update_checklist', ($this->on)(['edit' => [['id' => $this->items[0]['id'], 'is_done' => true]], 'add' => '', 'remove' => '']));
        toolAnswer($this->secret, 'update_checklist', ($this->on)(['edit' => [['id' => $this->items[0]['id'], 'text' => 'Uno', 'is_done' => '']]]));

        expect(($this->texts)())->toBe(['Uno' => true, 'Two' => false, 'Three' => false])
            ->and(toolError($this->secret, 'update_checklist', ($this->on)(['add' => '', 'edit' => ' ', 'remove' => ''])))->toContain('Give at least one thing to change');
    });

    it('changes everything or nothing', function (array $arguments, string $complaint) {
        $edit = [['id' => $this->items[0]['id'], 'is_done' => true]];
        $arguments = array_map(fn (mixed $value): mixed => $value instanceof Closure ? $value->call($this) : $value, $arguments);

        expect(toolError($this->secret, 'update_checklist', ($this->on)(['edit' => $edit, 'add' => ['Four'], ...$arguments])))->toContain($complaint)
            ->and(($this->texts)())->toBe(['One' => false, 'Two' => false, 'Three' => false]);
    })->with([
        'unknown item' => [['remove' => [999999]], 'has no item with the ID 999999'],
        'no ID' => [['edit' => [['text' => 'x']]], 'Give the ID of the item'],
        'nothing to change on an item' => [['edit' => fn () => [['id' => $this->items[0]['id'], 'done' => true]]], 'text'],
        'blank text' => [['edit' => fn () => [['id' => $this->items[0]['id'], 'text' => ' ', 'is_done' => true]]], 'An item needs text.'],
        'blank new item' => [['add' => ['Four', ' ']], 'required'],
        'not a list of items' => [['edit' => ['x']], 'must be an array'],
        'nothing' => [['edit' => [], 'add' => []], 'Give at least one thing to change'],
    ]);
});

describe('blockers', function () {
    it('names the card in the way of a circle', function () {
        $third = Card::factory()->for($this->ready, 'list')->for($this->harbor)->create();
        app(AddBlocker::class)->handle($this->person, $this->other, $third);
        app(AddBlocker::class)->handle($this->person, $third, $this->card);
        $block = fn (Card $blocker): string => toolError($this->limited, 'add_blocker', ($this->on)(['blocker' => $blocker->key]));

        expect($block($this->other))->toBe("{$third->key} already waits for {$this->card->key}, so {$this->card->key} can't wait for {$this->other->key}: neither could ever start.")
            ->and($block($this->card))->toBe("{$this->card->key} can't wait for itself.")
            ->and($this->card->isBlocked())->toBeFalse();
    });

    it('does not name a card in the way that the caller cannot see', function () {
        $secretCard = Card::factory()->for($this->ready, 'list')->for($this->hidden)->create(['title' => 'Classified card']);
        app(AddBlocker::class)->handle($this->person, $this->other, $secretCard);
        app(AddBlocker::class)->handle($this->person, $secretCard, $this->card);

        expect(toolError($this->limited, 'add_blocker', ($this->on)(['blocker' => $this->other->key])))
            ->toBe("A card you can't see already waits for {$this->card->key}, so {$this->card->key} can't wait for {$this->other->key}: neither could ever start.");
    });

    it('explains a blocker it cannot use', function () {
        $secretCard = Card::factory()->for($this->ready, 'list')->for($this->hidden)->create();
        $this->card->blockers()->attach($secretCard);
        $missing = fn (string $tool): string => toolError($this->limited, $tool, ($this->on)(['blocker' => 'TAR-999999']));

        foreach (['add_blocker', 'remove_blocker'] as $tool) {
            expect(toolError($this->limited, $tool, ($this->on)(['blocker' => $secretCard->key])))->toBe(str_replace('TAR-999999', $secretCard->key, $missing($tool)));
        }

        expect(toolError($this->secret, 'remove_blocker', ($this->on)(['blocker' => $this->other->key])))->toContain("doesn't wait for {$this->other->key}");

        app(DeleteCard::class)->handle($this->person, $this->other);
        expect(toolError($this->secret, 'add_blocker', ($this->on)(['blocker' => $this->other->key])))->toContain('is in the trash');
    });
});

describe('request IDs', function () {
    it('make a change once', function (string $tool, array $arguments, string $table) {
        $arguments = ($this->on)([...$arguments, 'request_id' => 'r']);
        $first = toolAnswer($this->secret, $tool, $arguments);

        expect(toolAnswer($this->secret, $tool, $arguments))->toEqual($first)
            ->and(DB::table($table)->count())->toBe(1);
    })->with([
        ['add_comment', ['text' => 'Once'], 'comments'],
        ['add_link', ['url' => 'https://example.com'], 'card_links'],
        ['update_checklist', ['add' => ['Once']], 'checklist_items'],
    ]);

    it('say when the result is gone', function () {
        $arguments = ($this->on)(['text' => 'Once', 'request_id' => 'r']);
        $comment = toolAnswer($this->secret, 'add_comment', $arguments)['comment'];
        toolAnswer($this->secret, 'delete_comment', ($this->on)(['comment' => $comment['id']]));

        expect(toolError($this->secret, 'add_comment', $arguments))->toContain('has been deleted since')
            ->and(Comment::count())->toBe(0);
    });

    it('do not tie a checklist to the claim on its card', function () {
        app(ClaimCard::class)->handle($this->builder->actingWith(ProjectAccess::everything()), $this->card);
        $arguments = ($this->on)(['add' => ['Once'], 'request_id' => 'r']);
        toolAnswer($this->secret, 'update_checklist', $arguments);
        travel(121)->minutes();

        expect(toolAnswer($this->secret, 'update_checklist', $arguments)['checklist'])->toHaveCount(1)
            ->and(Activity::where('event', ActivityEvent::ChecklistItemAdded)->count())->toBe(1);
    });
});
