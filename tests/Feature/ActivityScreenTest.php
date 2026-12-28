<?php

declare(strict_types=1);

use App\Actions\Activity\RecordActivity;
use App\Enums\ActivityEvent;
use App\Enums\ActivityKind;
use App\Enums\Role;
use App\Filament\Resources\Activities\Pages\ListActivities;
use App\Models\Activity;
use App\Models\Agent;
use App\Models\Card;
use App\Models\User;
use Filament\Tables\Columns\TextColumn;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Livewire\livewire;

/**
 * @param  array<string, scalar|null>  $properties
 */
function activity(ActivityEvent $event, User|Card $subject, User|Agent|null $actor, array $properties = []): Activity
{
    app(RecordActivity::class)->handle($event, $subject, $actor, $properties);

    return Activity::query()->latest('id')->firstOrFail();
}

it('keeps members off the Activity screen', function () {
    actingAs(User::factory()->create());

    get('/activity')->assertForbidden();
    get('/projects')->assertOk()->assertDontSee(url('/activity'))->assertDontSee(url('/users'));
    livewire(ListActivities::class)->assertForbidden();
});

it('shows admins the admin screens in the navigation', function () {
    actingAs(User::factory()->admin()->create());

    get('/projects')->assertOk()->assertSee(url('/activity'))->assertSee(url('/users'));
});

it('stops an open Activity screen when the admin is demoted', function () {
    actingAs($admin = User::factory()->admin()->create());
    $page = livewire(ListActivities::class)->assertOk();

    $admin->forceFill(['role' => Role::Member])->save();

    $page->call('$refresh')->assertForbidden();
});

it('says who did what, newest first', function () {
    actingAs($admin = User::factory()->admin()->create(['name' => 'Sam Rivera']));
    $card = Card::factory()->create();
    $moved = activity(ActivityEvent::CardMoved, $card, Agent::factory()->create(['name' => '<b>Builder</b>']), ['from' => 'To do', 'to' => 'Review']);
    $installed = activity(ActivityEvent::AppInstalled, $admin, null);

    livewire(ListActivities::class)
        ->assertCanSeeTableRecords([$installed, $moved], inOrder: true)
        ->assertSeeInOrder(['Server', 'Installed Tarmac', 'Moved card', 'To do → Review', $card->key])
        ->assertDontSeeHtml('<b>Builder</b>');
});

it('filters by who, kind and date', function () {
    actingAs($admin = User::factory()->admin()->create());
    $card = Card::factory()->create();
    // The same number as the admin, so the filter has to look at the type as well.
    $agent = Agent::factory()->create(['id' => $admin->id]);

    $byAdmin = activity(ActivityEvent::CommentAdded, $card, $admin);
    $byAgent = activity(ActivityEvent::CardClaimed, $card, $agent);
    $byServer = activity(ActivityEvent::CardDeletedForGood, $card, null);
    $old = activity(ActivityEvent::CommentAdded, $card, $admin);
    $old->forceFill(['created_at' => now()->subDays(8)])->save();

    $page = fn (string $filter, ?string $value, array $seen, array $unseen) => livewire(ListActivities::class)
        ->filterTable('since', null)
        ->filterTable($filter, $value)
        ->assertCanSeeTableRecords($seen)
        ->assertCanNotSeeTableRecords($unseen);

    livewire(ListActivities::class)->assertCanSeeTableRecords([$byAdmin])->assertCanNotSeeTableRecords([$old]);
    $page('since', null, [$old, $byAdmin], []);
    $byAgent->forceFill(['created_at' => now()->subHours(23)])->save();
    $byServer->forceFill(['created_at' => now()->subHours(25)])->save();
    $page('since', '1', [$byAdmin, $byAgent], [$byServer, $old]);
    $page('since', '30', [$old, $byAdmin], []);
    $page('who', "user:{$admin->id}", [$byAdmin, $old], [$byAgent, $byServer]);
    $page('who', "agent:{$agent->id}", [$byAgent], [$byAdmin, $byServer]);
    $page('who', 'server', [$byServer], [$byAdmin, $byAgent]);
    $page('kind', ActivityKind::Comments->value, [$byAdmin, $old], [$byAgent, $byServer]);
    $page('kind', ActivityKind::Claims->value, [$byAgent], [$byAdmin, $byServer]);
});

it('describes every event', function (ActivityEvent $event) {
    $activity = new Activity(['event' => $event, 'subject_name' => 'Harbor']);

    expect($event->getLabel())->not->toBe('')
        ->and($event->kind()->events())->toContain($event)
        ->and(fn () => $activity->detail())->not->toThrow(Throwable::class);
})->with(ActivityEvent::cases());

it('says what changed', function (ActivityEvent $event, array $properties, ?string $detail) {
    $activity = new Activity(['event' => $event, 'subject_name' => 'Harbor', 'properties' => $properties]);

    expect($activity->detail())->toBe($detail);
})->with([
    [ActivityEvent::ProjectEdited, ['changed' => 'color, repo', 'previous_name' => 'Harbor'], 'Color, repo'],
    [ActivityEvent::ProjectEdited, ['changed' => 'name', 'previous_name' => 'Port'], 'Was Port'],
    [ActivityEvent::CardLabelsChanged, ['added' => 'bug', 'removed' => ''], 'Added bug'],
    [ActivityEvent::CardLabelsChanged, ['added' => 'bug', 'removed' => 'docs'], 'Added bug; Removed docs'],
    [ActivityEvent::UserProjectLimitsChanged, ['projects' => null], 'All projects'],
    [ActivityEvent::UserProjectLimitsChanged, ['projects' => ''], 'No projects'],
    [ActivityEvent::CommentAdded, ['comment_id' => 3], null],
]);

it('wraps every name that people and apps choose', function (string $column) {
    actingAs(User::factory()->admin()->create());

    livewire(ListActivities::class)->assertTableColumnExists($column, fn (TextColumn $column): bool => $column->canWrap());
})->with(['actor_name', 'event', 'subject_name']);
