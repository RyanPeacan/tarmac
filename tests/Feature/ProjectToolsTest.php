<?php

declare(strict_types=1);

use App\Access\ProjectAccess;
use App\Actions\Projects\CreateProject;
use App\Actions\Projects\UpdateProject;
use App\Enums\ActivityEvent;
use App\Enums\Color;
use App\Models\Activity;
use App\Models\Agent;
use App\Models\Card;
use App\Models\HandledRequest;
use App\Models\Project;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    config(['app.debug' => false]);

    $this->builder = Agent::factory()->create(['name' => 'Builder']);
    $this->harbor = Project::factory()->create(['name' => 'Harbor', 'color' => Color::Red, 'repo' => 'github.com/example/harbor']);
    $this->hidden = Project::factory()->create(['name' => 'Classified', 'repo' => 'github.com/example/classified']);
    [$this->client, $this->secret] = makeToken([$this->builder]);
    [, $this->limited] = makeToken([$this->builder], [$this->harbor]);
    $this->names = fn (string $secret, array $filters = []): array => array_column(toolAnswer($secret, 'list_projects', $filters)['projects'], 'name');
});

it('lists projects by name, with their cards on the board', function () {
    Card::factory()->count(2)->for($this->harbor)->create();
    Card::factory()->for($this->harbor)->archived()->create();
    Project::factory()->archived()->create(['name' => 'Old']);

    expect(toolAnswer($this->limited, 'list_projects'))->toBe([
        'projects' => [['id' => $this->harbor->id, 'name' => 'Harbor', 'color' => 'red', 'repo' => 'github.com/example/harbor', 'icon' => false, 'links' => [], 'archived' => false, 'cards' => 2]],
        'total' => 1,
        'next_page' => null,
    ])
        ->and(($this->names)($this->secret))->toBe(['Classified', 'Harbor'])
        ->and(($this->names)($this->secret, ['search' => 'HARB']))->toBe(['Harbor'])
        ->and(($this->names)($this->secret, ['repo' => 'git@github.com:Example/Harbor.git']))->toBe(['Harbor'])
        ->and(($this->names)($this->secret, ['archived' => true]))->toBe(['Old'])
        ->and(($this->names)($this->limited, ['archived' => true]))->toBe([])
        ->and(($this->names)($this->limited, ['repo' => 'github.com/example/classified']))->toBe([]);
});

it('lists projects in pages', function () {
    Project::factory()->count(49)->create();
    $page = fn (int $page): array => toolAnswer($this->secret, 'list_projects', ['page' => $page]);

    expect($page(1))->projects->toHaveCount(50)->total->toBe(51)->next_page->toBe(2)
        ->and($page(2))->projects->toHaveCount(1)->next_page->toBeNull();
});

it('lets nobody with project limits create a project', function () {
    ['access' => $app] = connectApp(limitedTo($this->harbor));

    foreach ([$this->limited, $app] as $secret) {
        expect(callMcp($secret)->json('result.tools.*.name'))->not->toContain('create_project')->toContain('update_project');
        callTool($secret, 'create_project', ['name' => 'New'])->assertJsonPath('error.message', 'Tool [create_project] not found.');
    }

    expect(fn () => app(CreateProject::class)->handle($this->builder->actingWith(ProjectAccess::only([$this->harbor->id])), 'New', Color::Red))->toThrow(AuthorizationException::class)
        ->and(fn () => app(UpdateProject::class)->handle($this->builder->actingWith(ProjectAccess::only([$this->harbor->id])), $this->hidden, 'New', Color::Red, null))->toThrow(AuthorizationException::class)
        ->and(Project::count())->toBe(2);
});

it('gives a hidden project the same answer as one that does not exist', function () {
    $update = fn (mixed $project): string => toolError($this->limited, 'update_project', ['project' => $project, 'name' => 'Mine']);

    expect($update('Classified'))->toBe(str_replace('Nothing', 'Classified', $update('Nothing')))
        ->and($update($this->hidden->id))->toContain("can't see a project")
        ->and($this->hidden->fresh()->name)->toBe('Classified');
});

it('creates a project once for the same request ID', function () {
    $arguments = ['name' => ' Lighthouse ', 'repo' => 'https://sam:secret@github.com/example/Lighthouse.git', 'request_id' => 'r'];
    $first = toolAnswer($this->secret, 'create_project', $arguments)['project'];

    expect($first)->name->toBe('Lighthouse')->color->toBe('blue')->repo->toBe('github.com/example/lighthouse')->cards->toBe(0)
        ->and(toolAnswer($this->secret, 'create_project', $arguments)['project'])->toBe($first)
        ->and(Activity::where('event', ActivityEvent::ProjectCreated)->sole())->actor_name->toBe('Builder')->via->toBe('Builder CI');

    Project::find($first['id'])->forceFill(['archived_at' => now()])->save();
    expect(toolError($this->secret, 'create_project', $arguments))->toContain("can't see a project")->not->toContain('Lighthouse');
});

it('changes only what it is given', function () {
    $update = fn (array $arguments): array => toolAnswer($this->secret, 'update_project', ['project' => 'harbor', ...$arguments])['project'];

    expect($update(['color' => 'green']))->name->toBe('Harbor')->color->toBe('green')->repo->toBe('github.com/example/harbor')
        ->and($update(['repo' => 'github.com/example/port']))->color->toBe('green')->repo->toBe('github.com/example/port')
        ->and($update(['repo' => '', 'name' => null]))->name->toBe('Harbor')->repo->toBeNull()
        ->and($update(['name' => 'Port'])['name'])->toBe('Port')
        ->and(toolError($this->secret, 'update_project', ['project' => 'Port']))->toContain('Give at least one thing to change')
        ->and(toolError($this->secret, 'update_project', ['project' => 'Port', 'repo' => 'https://sam:secret@']))->toContain('Give the address of the repo')->not->toContain('secret');
});

it('takes a blank argument as not given', function () {
    expect(toolAnswer($this->secret, 'create_project', ['name' => 'New', 'color' => '', 'repo' => ''])['project'])->color->toBe('blue')->repo->toBeNull()
        ->and(toolAnswer($this->secret, 'update_project', ['project' => 'Harbor', 'name' => 'Port', 'color' => ' '])['project']['color'])->toBe('red')
        ->and(toolAnswer($this->secret, 'list_projects', ['page' => '', 'search' => '', 'repo' => '', 'archived' => '']))->total->toBe(3)->next_page->toBeNull();
});

it('keeps remembered requests through the migration, both ways', function () {
    $migration = require database_path('migrations/2026_12_28_000004_remember_more_than_cards.php');
    $card = Card::factory()->create();
    $remember = fn (string $key, string $type, int $id) => DB::table('handled_requests')->insert(['key' => $key, 'arguments' => 'a', 'result_type' => $type, 'result_id' => $id, 'created_at' => now()]);
    $remember('card', 'card', $card->id);
    $remember('gone', 'card', 999999);
    $remember('project', 'project', $this->harbor->id);

    $migration->down();
    expect(DB::table('handled_requests')->pluck('card_id', 'key')->all())->toBe(['card' => $card->id]);

    $migration->up();
    expect(HandledRequest::sole()->result->is($card))->toBeTrue();
})->skip(fn (): bool => DB::getDriverName() === 'mysql', 'Changing a table ends the transaction that tidies up after a test on MySQL.');
