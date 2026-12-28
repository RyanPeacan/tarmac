<?php

declare(strict_types=1);

use App\Access\ProjectAccess;
use App\Actions\Cards\ClaimCard;
use App\Models\Activity;
use App\Models\Agent;
use App\Models\BoardList;
use App\Models\Card;
use App\Models\Project;
use Tests\Fixtures\ToolCase;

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
]);

beforeEach(function () use ($tools) {
    config(['app.debug' => false]);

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
