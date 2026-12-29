<?php

declare(strict_types=1);

use App\Access\ProjectAccess;
use App\Actions\Cards\AddAttachment;
use App\Actions\Cards\AddComment;
use App\Actions\Cards\ClaimCard;
use App\Enums\Color;
use App\Enums\PullRequestState;
use App\Models\Activity;
use App\Models\Agent;
use App\Models\BoardList;
use App\Models\Card;
use App\Models\Project;
use App\Models\User;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Facades\Storage;
use Tests\Fixtures\ToolCase;

$attachFile = fn (Card $card) => app(AddAttachment::class)->handle(User::factory()->create(), $card, 'Classified.txt', Utils::streamFor('Classified')->detach());

/*
 * Every tool on /mcp needs a case here. It is checked for success, wrong input, a read-only
 * token, a project the token can't see, and a card that another agent holds.
 */
dataset('tools', $tools = [
    'whoami' => [fn () => new ToolCase(
        arguments: fn (Card $card) => [],
        worked: fn (Card $card, array $answer) => $answer['agents'][0]['name'] === 'Builder',
        wrong: null,
        complaint: null,
        changes: false,
    )],
    'get_board' => [fn () => new ToolCase(
        arguments: fn (Card $card) => [],
        worked: fn (Card $card, array $answer) => $answer['lists'][0] === ['id' => $card->list_id, 'name' => 'Ready', 'finished' => false, 'cards' => 1],
        wrong: null,
        complaint: null,
        changes: false,
    )],
    'list_cards' => [fn () => new ToolCase(
        arguments: fn (Card $card) => ['list' => 'Ready'],
        worked: fn (Card $card, array $answer) => array_column($answer['cards'], 'key') === [$card->key],
        wrong: ['list' => 'Nowhere'],
        complaint: 'You can\'t see a list called "Nowhere"',
        changes: false,
    )],
    'get_card' => [fn () => new ToolCase(
        arguments: fn (Card $card) => ['card' => $card->key],
        worked: fn (Card $card, array $answer) => $answer['card']['title'] === $card->title,
        wrong: ['card' => 'TAR-999999'],
        complaint: 'You can\'t see a card called "TAR-999999"',
        changes: false,
    )],
    'next_card' => [fn () => new ToolCase(
        arguments: fn (Card $card) => ['list' => 'Ready'],
        worked: fn (Card $card, array $answer) => ($answer['card']['key'] ?? null) === ($card->isClaimed() ? null : $card->key),
        wrong: ['list' => 'Nowhere'],
        complaint: 'You can\'t see a list called "Nowhere"',
        changes: false,
    )],
    'create_card' => [fn () => new ToolCase(
        arguments: fn (Card $card) => ['title' => 'New', 'list' => 'Ready', 'project' => $card->project_id],
        worked: fn (Card $card, array $answer) => $answer['card']['title'] === 'New' && Card::count() === 2,
        wrong: ['title' => ' '],
        complaint: 'The title field is required.',
        changes: true,
    )],
    'update_card' => [fn () => new ToolCase(
        arguments: fn (Card $card) => ['card' => $card->key, 'title' => 'Renamed', 'version' => 1],
        worked: fn (Card $card, array $answer) => $card->title === 'Renamed' && $answer['card']['title'] === 'Renamed',
        wrong: ['title' => ''],
        complaint: 'A card needs a title.',
        changes: true,
        isOnlyForHolder: true,
    )],
    'move_card' => [fn () => new ToolCase(
        arguments: fn (Card $card) => ['card' => $card->key, 'list' => 'Review'],
        worked: fn (Card $card, array $answer) => $card->list->name === 'Review' && $answer['card']['list']['name'] === 'Review',
        wrong: ['list' => 'Nowhere'],
        complaint: 'You can\'t see a list called "Nowhere"',
        changes: true,
        isOnlyForHolder: true,
    )],
    'claim_card' => [fn () => new ToolCase(
        arguments: fn (Card $card) => ['card' => $card->key],
        worked: fn (Card $card, array $answer) => $card->isClaimed() && $answer['card']['claimed_by'] === 'Builder',
        wrong: ['card' => 'TAR-999999'],
        complaint: 'You can\'t see a card called "TAR-999999"',
        changes: true,
        isOnlyForHolder: true,
    )],
    'release_card' => [fn () => new ToolCase(
        arguments: fn (Card $card) => ['card' => $card->key],
        worked: fn (Card $card, array $answer) => ! $card->isClaimed() && $answer['card']['claimed_by'] === null,
        wrong: ['card' => 7],
        complaint: 'Give the key of a card in "card"',
        changes: true,
        isOnlyForHolder: true,
    )],
    'archive_card' => [fn () => new ToolCase(
        arguments: fn (Card $card) => ['card' => $card->key],
        worked: fn (Card $card, array $answer) => $card->archived_at !== null && $answer['card']['state'] === 'archived',
        wrong: ['card' => ''],
        complaint: 'Give the key of a card in "card"',
        changes: true,
        isOnlyForHolder: true,
    )],
    'restore_card' => [fn () => new ToolCase(
        arguments: fn (Card $card) => ['card' => $card->key],
        worked: fn (Card $card, array $answer) => $card->archived_at === null && $answer['card']['state'] === 'on_board',
        wrong: ['card' => 'TAR-999999'],
        complaint: 'You can\'t see a card called "TAR-999999"',
        changes: true,
        prepare: fn (Card $card) => $card->forceFill(['archived_at' => now()])->save(),
    )],
    'delete_card' => [fn () => new ToolCase(
        arguments: fn (Card $card) => ['card' => $card->key],
        worked: fn (Card $card, array $answer) => $card->trashed() && $answer['card']['state'] === 'deleted',
        wrong: ['card' => 'TAR-999999'],
        complaint: 'You can\'t see a card called "TAR-999999"',
        changes: true,
        isOnlyForHolder: true,
    )],
    'add_comment' => [fn () => new ToolCase(
        arguments: fn (Card $card) => ['card' => $card->key, 'text' => 'On it'],
        worked: fn (Card $card, array $answer) => $card->comments()->sole()->body === 'On it' && $answer['comment']['text'] === 'On it',
        wrong: ['text' => ' '],
        complaint: 'The text field is required.',
        changes: true,
    )],
    'update_comment' => [fn () => new ToolCase(
        arguments: fn (Card $card) => ['card' => $card->key, 'comment' => $card->comments()->value('id'), 'text' => 'Done'],
        worked: fn (Card $card, array $answer) => $card->comments()->sole()->body === 'Done' && $answer['comment']['text'] === 'Done',
        wrong: ['comment' => 999999],
        complaint: 'has no comment with the ID 999999',
        changes: true,
        prepare: fn (Card $card) => app(AddComment::class)->handle(Agent::firstWhere('name', 'Builder')->actingWith(ProjectAccess::everything()), $card, 'Classified plan'),
    )],
    'delete_comment' => [fn () => new ToolCase(
        arguments: fn (Card $card) => ['card' => $card->key, 'comment' => $card->comments()->value('id')],
        worked: fn (Card $card, array $answer) => $card->comments()->doesntExist() && $answer['card']['key'] === $card->key,
        wrong: ['comment' => 'last'],
        complaint: 'Give the ID of the comment, which get_card shows.',
        changes: true,
        prepare: fn (Card $card) => app(AddComment::class)->handle(Agent::firstWhere('name', 'Builder')->actingWith(ProjectAccess::everything()), $card, 'Classified plan'),
    )],
    'update_checklist' => [fn () => new ToolCase(
        arguments: fn (Card $card) => ['card' => $card->key, 'add' => ['Test it']],
        worked: fn (Card $card, array $answer) => $card->checklistItems()->sole()->text === 'Test it' && $answer['checklist'][0]['text'] === 'Test it',
        wrong: ['remove' => [999999]],
        complaint: 'has no item with the ID 999999',
        changes: true,
        isOnlyForHolder: true,
    )],
    'add_link' => [fn () => new ToolCase(
        arguments: fn (Card $card) => ['card' => $card->key, 'url' => 'https://example.com/a'],
        worked: fn (Card $card, array $answer) => $card->links()->sole()->url === 'https://example.com/a' && $answer['links'][0]['url'] === 'https://example.com/a',
        wrong: ['url' => 'javascript:alert(1)'],
        complaint: 'Give the full address of a page',
        changes: true,
        isOnlyForHolder: true,
    )],
    'remove_link' => [fn () => new ToolCase(
        arguments: fn (Card $card) => ['card' => $card->key, 'link' => $card->links()->value('id')],
        worked: fn (Card $card, array $answer) => $card->links()->doesntExist() && $answer['links'] === [],
        wrong: ['link' => 999999],
        complaint: 'has no link with the ID 999999',
        changes: true,
        isOnlyForHolder: true,
        prepare: fn (Card $card) => $card->links()->create(['url' => 'https://example.com/a', 'title' => 'Classified page']),
    )],
    'update_pull_request' => [fn () => new ToolCase(
        arguments: fn (Card $card) => ['card' => $card->key, 'link' => $card->links()->value('id'), 'state' => 'merged'],
        worked: fn (Card $card, array $answer) => $card->pullRequestState() === PullRequestState::Merged && $answer['links'][0]['pull_request'] === ['state' => 'merged'],
        wrong: ['state' => 'draft'],
        complaint: 'Give the state of the pull request: open, merged or closed.',
        changes: true,
        isOnlyForHolder: true,
        prepare: fn (Card $card) => $card->links()->create(['url' => 'https://github.com/example/app/pull/1', 'title' => 'Classified page']),
    )],
    'add_blocker' => [fn () => new ToolCase(
        arguments: fn (Card $card) => ['card' => $card->key, 'blocker' => Card::where('title', 'Classified blocker')->sole()->key],
        worked: fn (Card $card, array $answer) => $card->isBlocked() && $answer['blocked_by'][0]['title'] === 'Classified blocker',
        wrong: ['blocker' => 'TAR-999999'],
        complaint: 'You can\'t see a card called "TAR-999999"',
        changes: true,
        isOnlyForHolder: true,
        prepare: fn (Card $card) => Card::factory()->for($card->list, 'list')->for($card->project)->create(['title' => 'Classified blocker']),
    )],
    'remove_blocker' => [fn () => new ToolCase(
        arguments: fn (Card $card) => ['card' => $card->key, 'blocker' => Card::where('title', 'Classified blocker')->sole()->key],
        worked: fn (Card $card, array $answer) => ! $card->isBlocked() && $answer['blocked_by'] === [],
        wrong: ['blocker' => 'TAR-999999'],
        complaint: 'You can\'t see a card called "TAR-999999"',
        changes: true,
        isOnlyForHolder: true,
        prepare: fn (Card $card) => $card->blockers()->attach(Card::factory()->for($card->list, 'list')->for($card->project)->create(['title' => 'Classified blocker'])),
    )],
    'watch_card' => [fn () => new ToolCase(
        arguments: fn (Card $card) => ['card' => $card->key],
        worked: fn (Card $card, array $answer) => $card->watchers()->sole()->name === 'Builder' && $answer['watchers'] === ['Builder'],
        wrong: ['card' => 'TAR-999999'],
        complaint: 'You can\'t see a card called "TAR-999999"',
        changes: true,
    )],
    'unwatch_card' => [fn () => new ToolCase(
        arguments: fn (Card $card) => ['card' => $card->key],
        worked: fn (Card $card, array $answer) => $card->watchers()->doesntExist() && $answer['watchers'] === [],
        wrong: ['card' => 'TAR-999999'],
        complaint: 'You can\'t see a card called "TAR-999999"',
        changes: true,
        prepare: fn (Card $card) => $card->watchers()->attach(Agent::firstWhere('name', 'Builder')),
    )],
    'start_upload' => [fn () => new ToolCase(
        arguments: fn (Card $card) => ['card' => $card->key, 'name' => 'log.txt'],
        worked: fn (Card $card, array $answer) => str_contains($answer['upload']['url'], '/files/tarmac_file_') && $answer['card']['key'] === $card->key,
        wrong: ['name' => ' '],
        complaint: 'The name field is required.',
        changes: true,
        isOnlyForHolder: true,
    )],
    'get_attachment' => [fn () => new ToolCase(
        arguments: fn (Card $card) => ['card' => $card->key, 'attachment' => $card->attachments()->value('id')],
        worked: fn (Card $card, array $answer) => $answer['attachment']['name'] === 'Classified.txt' && str_contains($answer['download']['url'], '/files/tarmac_file_'),
        wrong: ['attachment' => 999999],
        complaint: 'has no attachment with the ID 999999',
        changes: false,
        prepare: $attachFile,
    )],
    'delete_attachment' => [fn () => new ToolCase(
        arguments: fn (Card $card) => ['card' => $card->key, 'attachment' => $card->attachments()->value('id')],
        worked: fn (Card $card, array $answer) => $card->attachments()->doesntExist() && $answer['attachments'] === [],
        wrong: ['attachment' => 'last'],
        complaint: 'Give the ID of the attachment, which get_card shows.',
        changes: true,
        isOnlyForHolder: true,
        prepare: $attachFile,
    )],
    'list_projects' => [fn () => new ToolCase(
        arguments: fn (Card $card) => [],
        worked: fn (Card $card, array $answer) => $answer['projects'][0]['name'] === 'Classified project' && $answer['projects'][0]['cards'] === 1,
        wrong: ['repo' => 'nonsense'],
        complaint: 'Give the address of the repo',
        changes: false,
    )],
    'create_project' => [fn () => new ToolCase(
        arguments: fn (Card $card) => ['name' => 'Lighthouse', 'color' => 'red'],
        worked: fn (Card $card, array $answer) => $answer['project']['name'] === 'Lighthouse' && Project::where('name', 'Lighthouse')->sole()->color === Color::Red,
        wrong: ['color' => 'mauve'],
        complaint: 'The selected color is invalid.',
        changes: true,
    )],
    'update_project' => [fn () => new ToolCase(
        arguments: fn (Card $card) => ['project' => $card->project_id, 'name' => 'Renamed'],
        worked: fn (Card $card, array $answer) => $answer['project']['name'] === 'Renamed' && $card->project->name === 'Renamed',
        wrong: ['name' => ' '],
        complaint: 'A project needs a name.',
        changes: true,
    )],
    'start_project_icon_upload' => [fn () => new ToolCase(
        arguments: fn (Card $card) => ['project' => $card->project_id],
        worked: fn (Card $card, array $answer) => str_contains($answer['upload']['url'], '/files/tarmac_file_') && $answer['project']['id'] === $card->project_id,
        wrong: ['project' => 'Nowhere'],
        complaint: 'You can\'t see a project called "Nowhere"',
        changes: true,
    )],
    'sync_projects' => [fn () => new ToolCase(
        arguments: fn (Card $card) => ['projects' => [['app' => 'runner', 'machine_id' => 'env-1', 'machine' => 'Desktop', 'project_id' => 'p-1', 'title' => 'Lighthouse']]],
        worked: fn (Card $card, array $answer) => $answer['created'][0]['name'] === 'Lighthouse' && Project::where('name', 'Lighthouse')->sole()->links()->sole()->machine === 'Desktop',
        wrong: ['projects' => []],
        complaint: 'The projects field is required.',
        changes: true,
    )],
]);

beforeEach(function () use ($tools) {
    config(['app.debug' => false]);
    Storage::fake('local');

    $this->tool = $this->dataName() === '' ? '' : (string) collect(array_keys($tools))->first(fn (string $name): bool => str_contains((string) $this->dataName(), "\"{$name}\""));
    $this->builder = Agent::factory()->create(['name' => 'Builder']);
    [$ready] = BoardList::factory()->count(2)->sequence(['name' => 'Ready', 'position' => 1], ['name' => 'Review', 'position' => 2])->create();
    $this->project = Project::factory()->create(['name' => 'Classified project']);
    $this->card = Card::factory()->for($ready, 'list')->for($this->project)->create(['title' => 'Classified card']);
});

it('has a case for every tool', function () use ($tools) {
    [, $secret] = makeToken([$this->builder]);

    expect(callMcp($secret)->json('result.tools.*.name'))->toEqualCanonicalizing(array_keys($tools));
});

it('works', function (ToolCase $case) {
    [, $secret] = makeToken([$this->builder]);
    $case->prepare?->__invoke($this->card);

    $answer = toolAnswer($secret, $this->tool, ($case->arguments)($this->card));

    expect(($case->worked)(Card::withTrashed()->find($this->card->id), $answer))->toBeTrue();
})->with('tools');

it('explains wrong input and changes nothing', function (ToolCase $case) {
    if ($case->wrong === null) {
        expect(($case->arguments)($this->card))->toBe([]);

        return;
    }

    [, $secret] = makeToken([$this->builder]);
    $case->prepare?->__invoke($this->card);
    $changes = Activity::count();

    expect(toolError($secret, $this->tool, [...($case->arguments)($this->card), ...$case->wrong]))->toContain($case->complaint)
        ->and(Activity::count())->toBe($changes);
})->with('tools');

it('lets a read-only token read, and hides and refuses changes', function (ToolCase $case) {
    [, $secret] = makeToken([$this->builder], isReadOnly: true);
    $case->prepare?->__invoke($this->card);
    $changes = Activity::count();
    $isShown = in_array($this->tool, callMcp($secret)->json('result.tools.*.name'), true);

    expect($isShown)->toBe(! $case->changes);

    if ($case->changes) {
        callTool($secret, $this->tool, ($case->arguments)($this->card))->assertJsonPath('error.message', "Tool [{$this->tool}] not found.");
    } else {
        expect(($case->worked)($this->card->fresh(), toolAnswer($secret, $this->tool, ($case->arguments)($this->card))))->toBeTrue();
    }

    expect(Activity::count())->toBe($changes);
})->with('tools');

it('never shows or changes a card in a project the token can\'t see', function (ToolCase $case) {
    [, $secret] = makeToken([$this->builder], [Project::factory()->create(['name' => 'Harbor'])]);
    $case->prepare?->__invoke($this->card);
    $changes = Activity::count();
    $arguments = ($case->arguments)($this->card);

    $answer = callTool($secret, $this->tool, $arguments);

    expect($answer->content())->not->toContain('Classified')
        ->and(Activity::count())->toBe($changes);

    if (isset($arguments['card'])) {
        $missing = toolError($secret, $this->tool, [...$arguments, 'card' => 'TAR-999999']);
        expect($answer->json('result.content.0.text'))->toBe(str_replace('TAR-999999', $this->card->key, $missing));
    }
})->with('tools');

it('protects a card that another agent holds', function (ToolCase $case) {
    [, $secret] = makeToken([$this->builder]);
    $reviewer = Agent::factory()->create(['name' => 'Reviewer']);
    app(ClaimCard::class)->handle($reviewer->actingWith(ProjectAccess::everything()), $this->card);
    $case->prepare?->__invoke($this->card);
    $changes = Activity::count();
    $arguments = ($case->arguments)($this->card);

    if ($case->isOnlyForHolder) {
        expect(toolError($secret, $this->tool, $arguments))->toContain('claimed by Reviewer.')
            ->and(Activity::count())->toBe($changes)
            ->and($this->card->fresh()->isClaimedBy($reviewer))->toBeTrue();
    } else {
        $answer = toolAnswer($secret, $this->tool, $arguments);
        expect(($case->worked)($this->card->fresh(), $answer))->toBeTrue();
    }
})->with('tools');
