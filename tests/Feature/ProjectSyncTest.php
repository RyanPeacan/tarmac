<?php

declare(strict_types=1);

use App\Access\ProjectAccess;
use App\Actions\Projects\MoveProjectLink;
use App\Actions\Projects\RemoveProjectLink;
use App\Actions\Projects\SyncProjects;
use App\Actions\Projects\UpdateProject;
use App\Enums\ActivityEvent;
use App\Enums\Color;
use App\Filament\Resources\Activities\Pages\ListActivities;
use App\Filament\Resources\Projects\Pages\ListProjects;
use App\Models\Activity;
use App\Models\Agent;
use App\Models\Card;
use App\Models\Project;
use App\Models\ProjectLink;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

use function Pest\Laravel\actingAs;
use function Pest\Livewire\livewire;

beforeEach(function () {
    config(['app.debug' => false]);

    $this->builder = Agent::factory()->create(['name' => 'Builder']);
    [, $this->secret] = makeToken([$this->builder]);
    $this->sync = fn (array ...$projects): array => toolAnswer($this->secret, 'sync_projects', ['projects' => $projects]);
    $this->state = fn (): array => [
        Project::orderBy('id')->get()->toArray(),
        ProjectLink::orderBy('id')->get()->toArray(),
        Activity::count(),
    ];
});

/**
 * @return array<string, string>
 */
function appProject(string $title, ?string $repo = null, string $machine = 'Desktop', ?string $id = null): array
{
    return array_filter([
        'app' => 'runner',
        'machine_id' => "env-{$machine}",
        'machine' => $machine,
        'project_id' => $id ?? "{$machine}:".str_replace(' ', '-', $title),
        'title' => $title,
        'repo' => $repo,
    ], fn (?string $value): bool => $value !== null);
}

describe('sync_projects', function () {
    it('makes one project of the same repo on two machines', function () {
        $answer = ($this->sync)(
            appProject('Harbor', 'git@github.com:Example/Harbor.git'),
            appProject('Notes'),
            appProject('harbor-app', 'https://github.com/example/harbor', 'Laptop'),
        );

        [$harbor, $notes] = Project::orderBy('id')->get()->all();
        expect($answer)->toBe([
            'created' => [
                ['id' => $harbor->id, 'name' => 'Harbor', 'repo' => 'github.com/example/harbor'],
                ['id' => $notes->id, 'name' => 'Notes', 'repo' => null],
            ],
            'changed' => [],
            'unchanged' => 0,
            'skipped' => [],
        ])
            ->and($harbor->links->pluck('machine')->all())->toBe(['Desktop', 'Laptop'])
            ->and($notes->links->pluck('machine')->all())->toBe(['Desktop'])
            ->and($harbor->color)->not->toBe($notes->color)
            ->and(Activity::where('event', ActivityEvent::ProjectLinkAdded)->pluck('actor_name')->all())->toBe(['Builder', 'Builder', 'Builder']);
    });

    it('changes nothing the second time, in any order', function () {
        Project::factory()->create(['name' => 'Typed in', 'repo' => 'github.com/example/typed']);
        $moved = ProjectLink::factory()->create(['machine_id' => 'env-Desktop', 'app_project_id' => 'renamed-repo']);
        $moved->project->update(['repo' => 'github.com/example/old-name']);
        $list = [
            appProject('Harbor', 'github.com/example/harbor'),
            appProject('Harbor', 'github.com/example/harbor', 'Laptop'),
            appProject('Notes'),
            appProject('Typed', 'github.com/example/typed'),
            appProject('Renamed repo', 'github.com/example/new-name', id: 'renamed-repo'),
            appProject('Renamed repo', 'github.com/example/new-name', 'Laptop'),
        ];

        ($this->sync)(...$list);
        $before = ($this->state)();
        $this->travel(1)->minutes();

        expect(($this->sync)(...$list))->toBe(['created' => [], 'changed' => [], 'unchanged' => 4, 'skipped' => []])
            ->and(($this->sync)(...array_reverse($list))['unchanged'])->toBe(4)
            ->and(($this->state)())->toBe($before)
            ->and($moved->project->links()->pluck('machine')->all())->toBe(['Desktop', 'Laptop']);
    });

    it('leaves a link alone that a person moved to a project that is archived now', function () {
        $active = Project::factory()->create(['repo' => 'github.com/example/harbor']);
        $archived = Project::factory()->archived()->create(['repo' => null]);
        ProjectLink::factory()->for($archived)->create(['machine_id' => 'env-Desktop', 'machine' => 'Old name', 'app_project_id' => 'h', 'is_placed_by_hand' => true]);
        $before = ($this->state)();

        $answer = ($this->sync)(appProject('Harbor', 'github.com/example/harbor', id: 'h'));

        expect($answer)->toBe(['created' => [], 'changed' => [], 'unchanged' => 0, 'skipped' => [
            ['machine_id' => 'env-Desktop', 'project_id' => 'h', 'title' => 'Harbor', 'reason' => 'archived'],
        ]])
            ->and(($this->state)())->toBe($before)
            ->and($active->links()->count())->toBe(0);
    });

    it('names the project whose link changed, once', function () {
        Project::factory()->create(['repo' => 'github.com/example/harbor']);
        $chosen = Project::factory()->create(['name' => 'Chosen', 'repo' => null]);
        foreach (['h', 'x', 'y'] as $id) {
            ProjectLink::factory()->for($chosen)->create(['app' => 'runner', 'machine_id' => 'env-Desktop', 'machine' => 'Old name', 'app_project_id' => $id, 'is_placed_by_hand' => true]);
        }

        $answer = ($this->sync)(appProject('Harbor', 'github.com/example/harbor', id: 'h'), appProject('X', id: 'x'), appProject('Y', id: 'y'));

        expect($answer)->toBe(['created' => [], 'changed' => [['id' => $chosen->id, 'name' => 'Chosen', 'repo' => null]], 'unchanged' => 0, 'skipped' => []])
            ->and($chosen->links()->pluck('machine')->unique()->all())->toBe(['Desktop']);
    });

    it('finds a project by its repo first, then by its link', function () {
        $typed = Project::factory()->create(['name' => 'Harbor board', 'repo' => 'github.com/example/harbor']);
        ($this->sync)(appProject('Notes'));
        $notes = Project::firstWhere('name', 'Notes');

        ($this->sync)(appProject('Harbor', 'github.com/example/harbor'));
        expect($typed->links()->count())->toBe(1)->and(Project::count())->toBe(2);

        // The same project in the app now has a repo that nothing here has.
        $answer = ($this->sync)(appProject('Notes', 'github.com/example/notes'));
        expect($answer['changed'])->toBe([['id' => $notes->id, 'name' => 'Notes', 'repo' => 'github.com/example/notes']])
            ->and(Project::count())->toBe(2);

        ($this->sync)(appProject('Notes', 'github.com/example/harbor'));
        expect($typed->links()->count())->toBe(2)->and($notes->links()->count())->toBe(0);
    });

    it('keeps the name of a project that was renamed in the app, and takes the new name of a machine', function () {
        ($this->sync)(appProject('Harbor', 'github.com/example/harbor'), appProject('Notes'));
        $renamed = [...appProject('Port', 'github.com/example/harbor', id: 'Desktop:Harbor'), 'machine' => 'Studio'];

        expect(($this->sync)($renamed)['changed'][0]['name'])->toBe('Harbor')
            ->and(($this->sync)($renamed)['unchanged'])->toBe(1)
            ->and(Project::pluck('name')->all())->toBe(['Harbor', 'Notes'])
            ->and(ProjectLink::pluck('machine')->all())->toBe(['Studio', 'Desktop']);
    });

    it('leaves alone what is not in the list', function () {
        ($this->sync)(appProject('Harbor', 'github.com/example/harbor'), appProject('Harbor', 'github.com/example/harbor', 'Laptop'), appProject('Notes'));
        $before = ($this->state)();

        ($this->sync)(appProject('Harbor', 'github.com/example/harbor'));

        expect(($this->state)())->toBe($before);
    });

    it('never brings back an archived project or changes it', function () {
        ($this->sync)(appProject('Harbor', 'github.com/example/harbor'), appProject('Notes'));
        Project::query()->update(['archived_at' => now()]);
        $before = ($this->state)();

        $answer = ($this->sync)(
            [...appProject('Harbor', 'github.com/example/harbor'), 'machine' => 'Studio'],
            appProject('Harbor', 'github.com/example/harbor', 'Laptop'),
            appProject('Notes', 'github.com/example/notes'),
        );

        expect(array_column($answer['skipped'], 'reason'))->toBe(['archived', 'archived', 'archived'])
            ->and($answer['created'])->toBe([])
            ->and(($this->state)())->toBe($before);
    });

    it('prefers an active project over an archived one with the same repo', function () {
        Project::factory()->archived()->create(['repo' => 'github.com/example/harbor']);
        $active = Project::factory()->create(['repo' => 'github.com/example/harbor']);

        ($this->sync)(appProject('Harbor', 'github.com/example/harbor'));

        expect($active->links()->count())->toBe(1);
    });

    it('prefers the active project a link was moved to over an archived one with the repo', function () {
        ($this->sync)(appProject('Harbor', 'github.com/example/harbor'));
        $duplicate = Project::sole();
        $own = Project::factory()->create(['name' => 'My harbor']);
        app(MoveProjectLink::class)->handle(User::factory()->create(), ProjectLink::sole(), $own);
        $duplicate->forceFill(['archived_at' => now()])->save();
        $list = [appProject('Harbor', 'github.com/example/harbor'), appProject('Harbor', 'github.com/example/harbor', 'Laptop')];

        expect(($this->sync)(...$list)['skipped'])->toBe([])
            ->and($own->links()->pluck('machine')->all())->toBe(['Desktop', 'Laptop'])
            ->and($own->fresh()->repo)->toBe('github.com/example/harbor');

        $before = ($this->state)();
        ($this->sync)(...$list);
        expect(($this->state)())->toBe($before);
    });

    it('lets nobody with project limits claim the links of a hidden project with its repo', function () {
        $mine = Project::factory()->create(['name' => 'Mine']);
        ($this->sync)(appProject('Hidden', 'github.com/example/hidden'));
        [, $limited] = makeToken([$this->builder], [$mine]);
        $user = limitedTo($mine);
        $tool = collect(callMcp($limited)->json('result.tools'))->firstWhere('name', 'update_project');

        expect($tool['inputSchema']['properties'])->not->toHaveKey('repo')->toHaveKey('name')
            ->and(toolError($limited, 'update_project', ['project' => 'Mine', 'repo' => 'github.com/example/hidden']))->toContain('access to every project')
            ->and(fn () => app(UpdateProject::class)->handle($user, $mine, 'Mine', $mine->color, 'github.com/example/hidden'))->toThrow(AuthorizationException::class);

        actingAs($user);
        livewire(ListProjects::class)
            ->callAction(TestAction::make('edit')->table($mine), ['name' => 'Mine too', 'repo' => 'github.com/example/hidden'])
            ->assertHasNoFormErrors();

        expect($mine->fresh())->name->toBe('Mine too')->repo->toBeNull();
    });

    it('never lets in what is on the ignore list', function (array $ignored, array $appProject) {
        config(['tarmac.sync_ignore' => $ignored]);

        $answer = ($this->sync)($appProject, appProject('Harbor', 'github.com/example/harbor'));

        expect($answer['skipped'])->toBe([['machine_id' => 'env-Desktop', 'project_id' => $appProject['project_id'], 'title' => $appProject['title'], 'reason' => 'ignored']])
            ->and(Project::pluck('name')->all())->toBe(['Harbor'])
            ->and(ProjectLink::count())->toBe(1);
    })->with([
        'a name' => [['Other', 'secret  plans'], fn () => appProject(' Secret Plans ')],
        'part of a name' => [['secret*'], fn () => appProject('Secret plans', 'github.com/example/plans')],
        'a name with a slash' => [['Clients/Secret'], fn () => appProject('clients/secret')],
        'a repo' => [['https://github.com/Example/Secret.git'], fn () => appProject('Plans', 'git@github.com:example/secret.git')],
        'a repo over SSH on another port' => [['github.com/example-org/*'], fn () => appProject('Plans', 'ssh://git@ssh.github.com:443/example-org/plans.git')],
        'every repo of an owner' => [['github.com/example-org/*'], fn () => appProject('Plans', 'https://sam@github.com/Example-Org/plans')],
    ]);

    it('reads the ignore list from the settings', function () {
        $_SERVER['TARMAC_SYNC_IGNORE'] = ' Example app, ,github.com/example/* ';

        try {
            expect((require config_path('tarmac.php'))['sync_ignore'])->toBe(['Example app', 'github.com/example/*']);
        } finally {
            unset($_SERVER['TARMAC_SYNC_IGNORE']);
        }
    });

    it('reports what it can not use and syncs the rest', function () {
        $answer = ($this->sync)(
            appProject('Broken', 'not a repo'),
            appProject('Harbor', 'github.com/example/harbor'),
            appProject('Again', 'github.com/example/other', id: 'Desktop:Harbor'),
        );

        expect(array_column($answer['skipped'], 'reason', 'title'))->toBe(['Broken' => 'invalid_repo', 'Again' => 'duplicate'])
            ->and(Project::pluck('name')->all())->toBe(['Harbor']);
    });

    it('explains wrong input', function (array $wrong, string $complaint) {
        expect(toolError($this->secret, 'sync_projects', ['projects' => [appProject('Fine'), [...appProject('Harbor'), ...$wrong]]]))->toContain($complaint)
            ->and(Project::count())->toBe(0);
    })->with([
        [['app' => 'T3 Code'], 'as a short code in lower case'],
        [['machine_id' => 'env 1'], 'exactly as the app does'],
        [['project_id' => ''], 'project_id field is required'],
        [['title' => ' '], 'title field is required'],
        [['machine' => null], 'machine field is required'],
        [['repo' => ['a']], 'repo field must be a string'],
    ]);

    it('takes no more than 200 projects', function () {
        $projects = array_map(fn (int $number): array => appProject("Project {$number}"), range(1, 201));

        expect(toolError($this->secret, 'sync_projects', ['projects' => $projects]))->toContain('must not have more than 200 items');
    });

    it('is only for those who see every project', function () {
        $harbor = Project::factory()->create();
        [, $limited] = makeToken([$this->builder], [$harbor]);
        [, $readOnly] = makeToken([$this->builder], isReadOnly: true);
        ['access' => $app] = connectApp(limitedTo($harbor));

        foreach ([$limited, $readOnly, $app] as $secret) {
            expect(callMcp($secret)->json('result.tools.*.name'))->not->toContain('sync_projects');
            callTool($secret, 'sync_projects', ['projects' => [appProject('New')]])->assertJsonPath('error.message', 'Tool [sync_projects] not found.');
        }

        expect(fn () => app(SyncProjects::class)->handle($this->builder->actingWith(ProjectAccess::only([$harbor->id])), [appProject('New')]))->toThrow(AuthorizationException::class)
            ->and(Project::count())->toBe(1);
    });
});

it('tells agents where a project is in other apps', function () {
    ($this->sync)(appProject('Harbor', 'github.com/example/harbor'));
    $project = Project::sole();
    $card = Card::factory()->for($project)->create();
    $links = [['app' => 'runner', 'machine_id' => 'env-Desktop', 'machine' => 'Desktop', 'project_id' => 'Desktop:Harbor']];

    expect(toolAnswer($this->secret, 'get_card', ['card' => $card->key])['card']['project'])->toBe(['id' => $project->id, 'name' => 'Harbor', 'repo' => 'github.com/example/harbor', 'links' => $links])
        ->and(toolAnswer($this->secret, 'list_projects')['projects'][0]['links'])->toBe($links)
        ->and(toolAnswer($this->secret, 'get_card', ['card' => Card::factory()->create()->key])['card']['project'])->toBeNull();
});

describe('links on the project screen', function () {
    beforeEach(function () {
        $this->harbor = Project::factory()->create(['name' => 'Harbor', 'repo' => 'github.com/example/harbor', 'color' => Color::Teal]);
        $this->notes = Project::factory()->create(['name' => 'Notes']);
        ($this->sync)(appProject('Harbor', 'github.com/example/harbor'), appProject('Harbor', 'github.com/example/harbor', 'Laptop'));
        [$this->desktop, $this->laptop] = $this->harbor->links()->get()->all();
        $this->edit = TestAction::make('edit')->table($this->harbor);
    });

    it('shows them, and a moved link stays where it was put', function () {
        actingAs(User::factory()->admin()->create(['name' => 'Sam']));

        livewire(ListProjects::class)
            ->assertSee('Linked to Desktop and Laptop')
            ->mountAction($this->edit)
            ->assertMountedActionModalSee(['The same project in other apps', 'Desktop · runner', 'ID Desktop:Harbor'])
            ->assertSchemaStateSet(['links' => [$this->desktop->id => $this->harbor->id, $this->laptop->id => $this->harbor->id]])
            ->setActionData(['links' => [$this->desktop->id => $this->notes->id, $this->laptop->id => $this->harbor->id]])
            ->callMountedAction()
            ->assertHasNoFormErrors()
            ->assertNotified('Project saved');

        expect($this->desktop->fresh()->project_id)->toBe($this->notes->id)
            ->and($this->laptop->fresh()->project_id)->toBe($this->harbor->id);
        livewire(ListActivities::class)->assertSee('Desktop · runner, was Harbor');

        $before = ($this->state)();
        ($this->sync)(appProject('Harbor', 'github.com/example/harbor'), appProject('Harbor', 'github.com/example/harbor', 'Laptop'));
        expect(($this->state)())->toBe($before);
    });

    it('removes a link', function () {
        actingAs(User::factory()->create());

        livewire(ListProjects::class)
            ->callAction($this->edit, ['links' => [$this->desktop->id => 'remove', $this->laptop->id => $this->harbor->id]])
            ->assertHasNoFormErrors();

        expect($this->harbor->links()->pluck('id')->all())->toBe([$this->laptop->id])
            ->and(Activity::where('event', ActivityEvent::ProjectLinkRemoved)->sole()->detail())->toBe('Desktop · runner');
    });

    it('leaves a link alone that someone else moved in the meantime', function () {
        actingAs($user = User::factory()->create());
        $page = livewire(ListProjects::class)->mountAction($this->edit)->setActionData(['links' => [$this->desktop->id => 'remove', $this->laptop->id => $this->harbor->id]]);
        app(MoveProjectLink::class)->handle($user, $this->desktop, $this->notes);

        $page->callMountedAction()->assertHasNoFormErrors();

        expect($this->desktop->fresh()->project_id)->toBe($this->notes->id);
    });

    it('leaves a link alone that came after the form was opened', function () {
        actingAs($user = User::factory()->create());
        $page = livewire(ListProjects::class)->mountAction($this->edit)->setActionData(['name' => 'Port']);
        app(SyncProjects::class)->handle($user, [appProject('Harbor', 'github.com/example/harbor', 'Studio')]);

        $page->callMountedAction()->assertHasNoFormErrors();

        expect($this->harbor->fresh())->name->toBe('Port')
            ->and($this->harbor->links()->pluck('machine')->all())->toBe(['Desktop', 'Laptop', 'Studio']);
    });

    it('shows no field for a link that came after the form was opened', function () {
        actingAs($user = User::factory()->create());
        $page = livewire(ListProjects::class)->mountAction($this->edit)->setActionData(['name' => '']);
        app(SyncProjects::class)->handle($user, [appProject('Harbor', 'github.com/example/harbor', 'Studio')]);

        $page->callMountedAction()
            ->assertHasFormErrors(['name'])
            ->assertMountedActionModalSee('Laptop · runner')
            ->assertMountedActionModalDontSee('Studio · runner');
    });

    it('keeps a repo that a sync filled in while the form was open', function (bool $isLimited) {
        $user = $isLimited ? limitedTo($this->notes) : User::factory()->create();
        ProjectLink::factory()->for($this->notes)->create(['machine_id' => 'env-Desktop', 'app_project_id' => 'n']);
        actingAs($user);
        $page = livewire(ListProjects::class)->mountAction(TestAction::make('edit')->table($this->notes))->setActionData(['name' => 'Notebook']);
        app(SyncProjects::class)->handle(User::factory()->create(), [appProject('Notes', 'github.com/example/notes', id: 'n')]);

        $page->callMountedAction()->assertHasNoFormErrors();

        expect($this->notes->fresh())->name->toBe('Notebook')->repo->toBe('github.com/example/notes');
    })->with(['everyone' => false, 'someone with limits' => true]);

    it('tells projects with the same name apart', function () {
        $withRepo = Project::factory()->create(['name' => 'Notes', 'repo' => 'github.com/example/notes']);
        ($this->sync)(appProject('Notes', machine: 'Laptop', id: 'a'), appProject('Notes', machine: 'Laptop', id: 'b'));
        [$first, $second] = Project::latest('id')->limit(2)->get()->reverse()->values()->all();
        actingAs(User::factory()->create());

        livewire(ListProjects::class)
            ->mountAction($this->edit)
            ->assertMountedActionModalSee([
                "Notes (ID {$this->notes->id})",
                "Notes (github.com/example/notes, ID {$withRepo->id})",
                "Notes (Linked to Laptop, ID {$first->id})",
                "Notes (Linked to Laptop, ID {$second->id})",
            ])
            ->assertMountedActionModalDontSee('Harbor (');
    });

    it('keeps people with project limits to their own projects', function () {
        actingAs($user = limitedTo($this->harbor));
        $hidden = ProjectLink::factory()->for($this->notes)->create();

        livewire(ListProjects::class)
            ->mountAction($this->edit)
            ->assertMountedActionModalSee('Harbor')
            ->assertMountedActionModalDontSee('Notes')
            ->setActionData(['links' => [$this->desktop->id => $this->notes->id, $this->laptop->id => $this->harbor->id]])
            ->callMountedAction()
            ->assertHasFormErrors(["links.{$this->desktop->id}"]);

        expect(fn () => app(MoveProjectLink::class)->handle($user, $this->desktop, $this->notes))->toThrow(AuthorizationException::class)
            ->and(fn () => app(MoveProjectLink::class)->handle($user, $hidden, $this->harbor))->toThrow(AuthorizationException::class)
            ->and(fn () => app(RemoveProjectLink::class)->handle($user, $hidden))->toThrow(AuthorizationException::class)
            ->and($this->desktop->fresh()->project_id)->toBe($this->harbor->id)
            ->and($hidden->fresh()->project_id)->toBe($this->notes->id);
    });

    it('says nothing about links for a project without any', function () {
        actingAs(User::factory()->create());

        livewire(ListProjects::class)
            ->mountAction(TestAction::make('edit')->table($this->notes))
            ->assertMountedActionModalDontSee('The same project in other apps')
            ->setActionData(['name' => 'Notebook'])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        expect($this->notes->fresh()->name)->toBe('Notebook');
    });
});

it('rewrites repos that were saved with another name of the same host', function () {
    $migration = require database_path('migrations/2026_12_28_000010_create_project_links_table.php');
    $ids = array_map(fn (string $repo): int => DB::table('projects')->insertGetId(['name' => 'Old', 'color' => 'red', 'repo' => $repo]), [
        'www.github.com/example/a', 'ssh.github.com/example/b', 'altssh.gitlab.com/example/c', 'git.example.com/example/d',
    ]);

    $migration->down();
    $migration->up();

    expect(DB::table('projects')->whereIn('id', $ids)->orderBy('id')->pluck('repo')->all())
        ->toBe(['github.com/example/a', 'github.com/example/b', 'gitlab.com/example/c', 'git.example.com/example/d']);
})->skip(fn (): bool => DB::getDriverName() === 'mysql', 'Changing a table ends the transaction that tidies up after a test on MySQL.');
