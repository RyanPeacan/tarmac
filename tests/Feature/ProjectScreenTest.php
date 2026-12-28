<?php

declare(strict_types=1);

use App\Actions\Users\SetProjectLimits;
use App\Enums\Color;
use App\Filament\Resources\Projects\Pages\ListProjects;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Models\Card;
use App\Models\Project;
use App\Models\User;
use Filament\Actions\Testing\TestAction;

use function Pest\Laravel\actingAs;
use function Pest\Livewire\livewire;

function limitedTo(Project ...$projects): User
{
    $user = User::factory()->create();
    app(SetProjectLimits::class)->handle(User::factory()->admin()->create(), $user, array_column($projects, 'id'));

    return $user->fresh();
}

it('creates and edits a project', function () {
    actingAs(User::factory()->create());

    livewire(ListProjects::class)
        ->callAction('create', ['name' => 'Harbor', 'color' => 'teal', 'repo' => 'https://github.com/Example/App.git'])
        ->assertHasNoFormErrors()
        ->assertNotified('Project created');

    $project = Project::sole();
    expect($project)->name->toBe('Harbor')->color->toBe(Color::Teal)->repo->toBe('github.com/example/app');

    livewire(ListProjects::class)
        ->mountAction(TestAction::make('edit')->table($project))
        ->assertSchemaStateSet(['name' => 'Harbor', 'color' => Color::Teal, 'repo' => 'github.com/example/app'])
        ->setActionData(['name' => 'Harbor Booking', 'color' => 'pink', 'repo' => ''])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    expect($project->fresh())->name->toBe('Harbor Booking')->color->toBe(Color::Pink)->repo->toBeNull();
});

it('explains a wrong repo in the form', function () {
    actingAs(User::factory()->create());

    livewire(ListProjects::class)
        ->callAction('create', ['name' => 'Harbor', 'color' => 'teal', 'repo' => 'not a repo'])
        ->assertHasFormErrors(['repo' => 'Give the address of the repo, such as github.com/example/app.']);

    expect(Project::count())->toBe(0);
});

it('says how long ago a project was archived, not a date in another time zone', function () {
    Project::factory()->create(['archived_at' => now()->subHours(3)]);
    actingAs(User::factory()->create());

    livewire(ListProjects::class)->assertSee('Archived 3 hours ago');
});

it('archives and restores a project', function () {
    actingAs(User::factory()->create());
    $project = Project::factory()->create(['name' => '<b>Harbor</b>']);
    $page = livewire(ListProjects::class);

    $page->callAction([TestAction::make('edit')->table($project), TestAction::make('archive')])
        ->assertNotified('&lt;b&gt;Harbor&lt;/b&gt; archived');
    expect($project->fresh()->isArchived())->toBeTrue();

    $page->assertActionHidden(TestAction::make('edit')->table($project))
        ->callAction(TestAction::make('restore')->table($project));
    expect($project->fresh()->isArchived())->toBeFalse();
});

it('sorts projects into tabs with counts', function () {
    actingAs(User::factory()->create());
    $active = Project::factory()->create();
    $archived = Project::factory()->archived()->create();

    livewire(ListProjects::class)
        ->assertCanSeeTableRecords([$active, $archived])
        ->set('activeTab', 'active')
        ->assertCanSeeTableRecords([$active])->assertCanNotSeeTableRecords([$archived])
        ->set('activeTab', 'archived')
        ->assertCanSeeTableRecords([$archived])->assertCanNotSeeTableRecords([$active]);
});

it('shows a limited person only their projects', function () {
    $mine = Project::factory()->create(['name' => 'Harbor']);
    $other = Project::factory()->create(['name' => 'Harbor secret']);
    Project::factory()->archived()->create();
    Card::factory()->for($mine)->create();
    actingAs(limitedTo($mine));

    $page = livewire(ListProjects::class)
        ->assertCanSeeTableRecords([$mine])
        ->assertCanNotSeeTableRecords([$other])
        ->assertDontSee('Harbor secret')
        ->assertTableColumnStateSet('cards_count', 1, $mine)
        ->assertActionHidden('create')
        ->searchTable('secret')
        ->assertCountTableRecords(0);

    $tabs = $page->instance()->getTabs();
    expect($tabs['all']->getBadge())->toBe('1')
        ->and($tabs['active']->getBadge())->toBe('1')
        ->and($tabs['archived']->getBadge())->toBe('0');
});

it("stops a limited person opening someone else's project", function () {
    $mine = Project::factory()->create();
    $other = Project::factory()->create();
    actingAs(limitedTo($mine));
    $mounted = fn (Project $project): array => livewire(ListProjects::class)
        ->call('mountAction', 'edit', [], ['table' => true, 'recordKey' => (string) $project->id])
        ->instance()
        ->mountedActions;

    expect($mounted($mine))->toHaveCount(1)->and($mounted($other))->toBe([]);
});

it('limits a member to some projects and lifts the limits', function () {
    actingAs(User::factory()->admin()->create());
    $member = User::factory()->create();
    [$shown, $hidden] = Project::factory(2)->create();
    $limits = TestAction::make('projectLimits')->table($member);

    livewire(ListUsers::class)
        ->callAction($limits, ['all_projects' => false, 'projects' => [$shown->id]])
        ->assertHasNoFormErrors()
        ->assertSee('Only 1 project');
    expect($member->fresh()->projectAccess())->allows($shown->id)->toBeTrue()->allows($hidden->id)->toBeFalse();

    livewire(ListUsers::class)
        ->mountAction($limits)
        ->assertSchemaStateSet(['all_projects' => false, 'projects' => [$shown->id]])
        ->setActionData(['all_projects' => true])
        ->callMountedAction()
        ->assertHasNoFormErrors();
    expect($member->fresh()->projectAccess()->isLimited())->toBeFalse();
});

it('says when a member sees no projects', function () {
    actingAs(User::factory()->admin()->create());
    app(SetProjectLimits::class)->handle(auth()->user(), User::factory()->create(), []);

    livewire(ListUsers::class)->assertSee('No projects');
});

it('offers no project limits for admins, who see everything', function () {
    actingAs($admin = User::factory()->admin()->create());

    livewire(ListUsers::class)->assertActionHidden(TestAction::make('projectLimits')->table($admin));
});
