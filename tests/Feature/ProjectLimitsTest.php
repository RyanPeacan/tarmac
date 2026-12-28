<?php

declare(strict_types=1);

use App\Actions\Cards\ArchiveCard;
use App\Actions\Cards\CreateCard;
use App\Actions\Cards\DeleteCard;
use App\Actions\Cards\MoveCard;
use App\Actions\Cards\RestoreCard;
use App\Actions\Cards\UpdateCard;
use App\Actions\Projects\ArchiveProject;
use App\Actions\Projects\CreateProject;
use App\Actions\Projects\RestoreProject;
use App\Actions\Projects\UpdateProject;
use App\Actions\Users\SetProjectLimits;
use App\Enums\ActivityEvent;
use App\Enums\CardPlace;
use App\Enums\Color;
use App\Enums\Role;
use App\Enums\UserStatus;
use App\Exceptions\InvalidPlaceException;
use App\Models\Activity;
use App\Models\BoardList;
use App\Models\Card;
use App\Models\Project;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

beforeEach(function () {
    $this->list = BoardList::factory()->create();
    [$this->mine, $this->theirs] = Project::factory()->count(2)->create();
    $this->visible = Card::factory()->for($this->list, 'list')->for($this->mine)->create();
    $this->hidden = Card::factory()->for($this->list, 'list')->for($this->theirs)->create();
    $this->loose = Card::factory()->for($this->list, 'list')->create();

    $this->admin = User::factory()->admin()->create();
    $this->limited = User::factory()->create();
    app(SetProjectLimits::class)->handle($this->admin, $this->limited, [$this->mine->id]);
    $this->limited->refresh();
    Activity::query()->delete();
});

it('shows a limited person only their projects and cards', function () {
    expect(Card::visibleTo($this->limited)->pluck('id')->all())->toBe([$this->visible->id])
        ->and(Project::visibleTo($this->limited)->pluck('id')->all())->toBe([$this->mine->id])
        ->and($this->list->cards()->visibleTo($this->limited)->count())->toBe(1)
        ->and(Card::visibleTo($this->limited)->whereCardKey($this->hidden->key)->exists())->toBeFalse()
        ->and(Card::visibleTo($this->limited)->whereCardKey($this->visible->key)->exists())->toBeTrue()
        ->and($this->limited->can('view', $this->visible))->toBeTrue()
        ->and($this->limited->can('view', $this->hidden))->toBeFalse()
        ->and($this->limited->can('view', $this->loose))->toBeFalse()
        ->and($this->limited->can('view', $this->theirs))->toBeFalse();
});

it('refuses every change by a limited person outside their projects', function (string $which) {
    $card = $this->{$which};
    $trashed = Card::factory()->for($this->list, 'list')->create(['project_id' => $card->project_id, 'deleted_at' => now()]);
    $other = BoardList::factory()->create();

    $changes = [
        fn () => app(CreateCard::class)->handle($this->limited, $this->list, 'New', null, $card->project),
        fn () => app(UpdateCard::class)->handle($this->limited, $card, 1, 'New', null, $card->project),
        fn () => app(UpdateCard::class)->handle($this->limited, $card, 1, 'New', null, $this->mine),
        fn () => app(UpdateCard::class)->handle($this->limited, $this->visible, 1, 'New', null, $card->project),
        fn () => app(MoveCard::class)->handle($this->limited, $card, $other),
        fn () => app(ArchiveCard::class)->handle($this->limited, $card),
        fn () => app(DeleteCard::class)->handle($this->limited, $card),
        fn () => app(RestoreCard::class)->handle($this->limited, $trashed),
    ];

    foreach ($changes as $change) {
        expect($change)->toThrow(AuthorizationException::class);
    }

    expect(fn () => app(MoveCard::class)->handle($this->limited, $this->visible, $this->list, CardPlace::After, $card))
        ->toThrow(InvalidPlaceException::class)
        ->and(Activity::count())->toBe(0);
})->with(['hidden', 'loose']);

it('lets a limited person work in their own project', function () {
    $card = app(CreateCard::class)->handle($this->limited, $this->list, 'New', null, $this->mine);
    app(UpdateCard::class)->handle($this->limited, $card, 1, 'Newer', null, $this->mine);
    app(MoveCard::class)->handle($this->limited, $card, $this->list, CardPlace::Before, $this->visible);
    app(UpdateProject::class)->handle($this->limited, $this->mine, 'Renamed', Color::Red, null);

    expect(Activity::count())->toBe(4);
});

it('stops a limited person creating projects or changing others', function () {
    $archived = Project::factory()->archived()->create();

    $changes = [
        fn () => app(CreateProject::class)->handle($this->limited, 'New', Color::Red),
        fn () => app(UpdateProject::class)->handle($this->limited, $this->theirs, 'New', Color::Red, null),
        fn () => app(ArchiveProject::class)->handle($this->limited, $this->theirs),
        fn () => app(RestoreProject::class)->handle($this->limited, $archived),
    ];

    foreach ($changes as $change) {
        expect($change)->toThrow(AuthorizationException::class);
    }
});

it('shows nothing to someone limited to no projects, or who is not active', function (array $state) {
    $user = User::factory()->create($state);

    expect(Card::visibleTo($user)->count())->toBe(0)
        ->and(Project::visibleTo($user)->count())->toBe(0)
        ->and($user->can('create', [Card::class, null]))->toBeFalse()
        ->and($user->can('create', Project::class))->toBeFalse();
})->with([
    'no projects' => [['has_project_limits' => true]],
    'deactivated' => [['status' => UserStatus::Deactivated]],
    'deactivated admin' => [['status' => UserStatus::Deactivated, 'role' => Role::Admin]],
]);

it('shows admins everything, even with limits set', function () {
    app(SetProjectLimits::class)->handle($this->admin, $this->admin, []);

    expect(Card::visibleTo($this->admin->fresh())->count())->toBe(3);
});

it('sets and lifts limits, recording each change once', function () {
    $set = app(SetProjectLimits::class);
    $set->handle($this->admin, $this->limited, [$this->mine->id]);
    expect(Activity::count())->toBe(0);

    $set->handle($this->admin, $this->limited, [$this->theirs->id]);
    expect(Activity::sole())->event->toBe(ActivityEvent::UserProjectLimitsChanged)
        ->properties->toBe(['projects' => $this->theirs->name])
        ->and(Card::visibleTo($this->limited->fresh())->pluck('id')->all())->toBe([$this->hidden->id]);

    $set->handle($this->admin, $this->limited, null);
    expect(Activity::count())->toBe(2)
        ->and(Card::visibleTo($this->limited->fresh())->count())->toBe(3);

    expect(fn () => $set->handle(User::factory()->create(), $this->limited, null))->toThrow(AuthorizationException::class);
});
