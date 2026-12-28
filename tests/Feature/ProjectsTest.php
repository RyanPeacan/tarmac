<?php

declare(strict_types=1);

use App\Actions\Cards\ArchiveCard;
use App\Actions\Cards\CreateCard;
use App\Actions\Cards\DeleteCard;
use App\Actions\Cards\RestoreCard;
use App\Actions\Cards\UpdateCard;
use App\Actions\Projects\ArchiveProject;
use App\Actions\Projects\CreateProject;
use App\Actions\Projects\RestoreProject;
use App\Actions\Projects\UpdateProject;
use App\Enums\ActivityEvent;
use App\Enums\Color;
use App\Events\CardFinished;
use App\Events\CardLanded;
use App\Exceptions\InvalidRepoException;
use App\Models\Activity;
use App\Models\BoardList;
use App\Models\Card;
use App\Models\Project;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Event;

beforeEach(function () {
    $this->user = User::factory()->create();
});

it('records each change to a project once', function () {
    $project = app(CreateProject::class)->handle($this->user, 'Old', Color::Red);
    app(UpdateProject::class)->handle($this->user, $project, 'New', Color::Red, null);
    app(UpdateProject::class)->handle($this->user, $project, 'New', Color::Red, null);
    app(ArchiveProject::class)->handle($this->user, $project);
    app(RestoreProject::class)->handle($this->user, $project);

    expect(Activity::orderBy('id')->pluck('event')->all())->toBe([
        ActivityEvent::ProjectCreated,
        ActivityEvent::ProjectEdited,
        ActivityEvent::ProjectArchived,
        ActivityEvent::ProjectRestored,
    ])->and($project->fresh()->name)->toBe('New');
});

it('stores every way of writing a repo the same way', function (?string $given, ?string $stored) {
    expect(app(CreateProject::class)->handle($this->user, 'New', Color::Red, $given)->fresh()->repo)->toBe($stored);
})->with([
    ['github.com/example/app', 'github.com/example/app'],
    ['https://github.com/Example/App.git', 'github.com/example/app'],
    ['https://ada:secret@github.com/example/app/', 'github.com/example/app'],
    ['https://github.com/example/app?token=secret', 'github.com/example/app'],
    ['git@github.com:example/app.git', 'github.com/example/app'],
    ['ssh://git@github.com:22/example/app.git', 'github.com/example/app'],
    ['ssh://git@git.example.com:2222/example/app.git', 'git.example.com/example/app'],
    ['git@github.com:1234/app.git', 'github.com/1234/app'],
    ['https://www.github.com/example/app', 'github.com/example/app'],
    ['ssh://git@ssh.github.com:443/example/app.git', 'github.com/example/app'],
    ['ssh://git@altssh.gitlab.com:443/example/app.git', 'gitlab.com/example/app'],
    ['https://ada:s3#cr@et@github.com/example/app', 'github.com/example/app'],
    [' ', null],
    [null, null],
]);

it('refuses a repo that is not an address, without repeating it', function (string $given) {
    expect(fn () => app(CreateProject::class)->handle($this->user, 'New', Color::Red, $given))
        ->toThrow(fn (InvalidRepoException $exception) => expect($exception->getMessage())->not->toContain('secret'));

    expect(Project::count())->toBe(0);
})->with([
    'git clone https://ada:secret@github.com/example/app.git',
    'https://ada:secret/2@github.com/example/app',
    'https://github.com/example/app?user=secret@example.com/other',
    'https://github.com/example/app/tree/main/@types/secret',
    'origin https://ada:secret@github.com/example/app.git (fetch)',
    'https://https://github.com/example/secret',
    'secret',
    'https://secret@github.com',
]);

it('hides the cards of an archived project and brings them back in place', function () {
    Event::fake([CardLanded::class, CardFinished::class]);
    $list = BoardList::factory()->create();
    $project = Project::factory()->create();
    $before = Card::factory()->for($list, 'list')->create();
    $hidden = Card::factory()->for($list, 'list')->for($project)->create();
    $after = Card::factory()->for($list, 'list')->create();
    Card::factory()->for(BoardList::factory()->finished(), 'list')->for($project)->create();
    $archived = Card::factory()->archived()->for($list, 'list')->for($project)->create();

    app(ArchiveProject::class)->handle($this->user, $project);

    expect($list->cards()->onBoard()->ordered()->pluck('id')->all())->toBe([$before->id, $after->id])
        ->and($hidden->fresh()->isOnBoard())->toBeFalse();
    Event::assertDispatchedTimes(CardFinished::class, 1);
    Event::assertDispatched(fn (CardFinished $event): bool => $event->card->is($hidden));

    app(RestoreProject::class)->handle($this->user, $project);

    expect($list->cards()->onBoard()->ordered()->pluck('id')->all())->toBe([$before->id, $hidden->id, $after->id])
        ->and($archived->fresh()->isOnBoard())->toBeFalse();
    Event::assertDispatchedTimes(CardLanded::class, 2);
});

it('takes no new cards in an archived project, and leaves its cards alone', function () {
    $project = Project::factory()->archived()->create();
    $hidden = Card::factory()->for($project)->create();
    $trashed = Card::factory()->for($project)->create(['deleted_at' => now()]);
    $other = Card::factory()->create();

    $changes = [
        fn () => app(CreateCard::class)->handle($this->user, $other->list, 'New', null, $project),
        fn () => app(UpdateCard::class)->handle($this->user, $other, 1, 'New', null, $project),
        fn () => app(UpdateCard::class)->handle($this->user, $hidden, 1, 'New', null, null),
        fn () => app(ArchiveCard::class)->handle($this->user, $hidden),
        fn () => app(RestoreCard::class)->handle($this->user, $trashed),
        fn () => app(ArchiveProject::class)->handle($this->user, $project),
    ];

    foreach ($changes as $change) {
        expect($change)->toThrow(AuthorizationException::class);
    }

    app(DeleteCard::class)->handle($this->user, $hidden);
    expect($hidden->fresh()->trashed())->toBeTrue();
});
