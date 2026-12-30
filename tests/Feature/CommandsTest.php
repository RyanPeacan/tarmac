<?php

declare(strict_types=1);

use App\Actions\Lists\CreateStartingLists;
use App\Enums\ActivityEvent;
use App\Enums\Color;
use App\Enums\FileType;
use App\Enums\PullRequestState;
use App\Enums\StartingLists;
use App\Models\Activity;
use App\Models\Agent;
use App\Models\BoardList;
use App\Models\Card;
use App\Models\CardLink;
use App\Models\Label;
use App\Models\Project;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\PendingCommand;
use Laravel\Passport\Passport;

use function Pest\Laravel\artisan;
use function Pest\Laravel\travel;

function installChoosing(string $lists): PendingCommand
{
    return artisan('tarmac:install')->expectsChoice('Which lists do you want to start with?', $lists, [
        'general' => 'General: Backlog, To do, In progress, Review, Done',
        'coding' => 'Coding: Backlog, To do, Needs Attention, In Progress, PR, Done',
    ], strict: true);
}

it('creates the first admin', function () {
    installChoosing('general')
        ->expectsQuestion('Your name', 'Ada')
        ->expectsQuestion('Your email address', 'Ada@example.com')
        ->expectsQuestion('Choose a password', 'a-long-password')
        ->assertSuccessful();

    expect(User::sole())
        ->email->toBe('ada@example.com')
        ->isAdmin()->toBeTrue()
        ->app_authentication_secret->toBeNull()
        ->and(Activity::sole())->event->toBe(ActivityEvent::AppInstalled)->actor_id->toBeNull()
        ->and(BoardList::ordered()->pluck('is_finished', 'name')->all())->toBe([
            'Backlog' => false,
            'To do' => false,
            'In progress' => false,
            'Review' => false,
            'Done' => true,
        ]);
});

it('creates the keys that sign chat apps in, once', function () {
    $folder = sys_get_temp_dir().'/tarmac-keys-'.bin2hex(random_bytes(4));
    mkdir($folder);
    Passport::loadKeysFrom($folder);
    User::factory()->admin()->create();
    BoardList::factory()->create();

    artisan('tarmac:install')->run();
    expect(glob("{$folder}/*"))->toBe([]);

    config(['passport.private_key' => null]);
    touch("{$folder}/oauth-public.key");
    artisan('tarmac:install')->expectsOutputToContain('could not be created')->assertFailed();
    unlink("{$folder}/oauth-public.key");
    artisan('tarmac:install')->expectsOutputToContain('Created the keys')->run();
    $key = file_get_contents("{$folder}/oauth-private.key");
    artisan('tarmac:install')->run();

    expect($key)->toContain('PRIVATE KEY')->and(file_get_contents("{$folder}/oauth-private.key"))->toBe($key);
    array_map(unlink(...), glob("{$folder}/*"));
    rmdir($folder);
    Passport::$keyPath = null;
});

it('refuses to install twice, but adds the starting lists when there are none', function () {
    User::factory()->admin()->deactivated()->create();

    installChoosing('general')->assertFailed();

    expect(User::count())->toBe(1)->and(BoardList::count())->toBe(5);

    artisan('tarmac:install')->assertFailed();

    expect(BoardList::count())->toBe(5);
});

it('can start with the coding lists', function () {
    User::factory()->admin()->create();

    installChoosing('coding')->assertFailed();

    expect(BoardList::ordered()->pluck('is_finished', 'name')->all())->toBe([
        'Backlog' => false,
        'To do' => false,
        'Needs Attention' => false,
        'In Progress' => false,
        'PR' => false,
        'Done' => true,
    ]);
});

it('starts with the general lists when nobody can answer', function () {
    User::factory()->admin()->create();

    $this->withoutMockingConsoleOutput()->artisan('tarmac:install', ['--no-interaction' => true]);

    expect(BoardList::ordered()->pluck('name')->all())->toBe(['Backlog', 'To do', 'In progress', 'Review', 'Done']);
});

it('leaves the lists of a board that has any as they are', function () {
    User::factory()->admin()->create();
    BoardList::factory()->create(['name' => 'Ideas']);

    artisan('tarmac:install')->assertFailed();
    app(CreateStartingLists::class)->handle(StartingLists::Coding);

    expect(BoardList::pluck('name')->all())->toBe(['Ideas']);
});

it('lets a locked-out person back in', function () {
    $user = User::factory()->admin()->create(['email' => 'ada@example.com']);

    RateLimiter::increment($user->loginRateLimitKey(), amount: 10);

    artisan('tarmac:recover', ['email' => 'Ada@example.com'])
        ->expectsQuestion("Choose a new password for {$user->name}", 'a-new-long-password')
        ->assertSuccessful();

    expect($user->fresh())
        ->app_authentication_secret->toBeNull()
        ->app_authentication_recovery_codes->toBeNull()
        ->session_version->toBe(2)
        ->and(RateLimiter::attempts($user->loginRateLimitKey()))->toBe(0)
        ->and(Hash::check('a-new-long-password', $user->fresh()->password))->toBeTrue()
        ->and(Activity::sole()->event)->toBe(ActivityEvent::UserRecovered);
});

it('says that recovering someone revoked their admin tokens', function () {
    makeAdminToken(User::factory()->admin()->create(['name' => 'Ada', 'email' => 'ada@example.com']));

    artisan('tarmac:recover', ['email' => 'ada@example.com'])
        ->expectsQuestion('Choose a new password for Ada', 'a-new-long-password')
        ->expectsOutputToContain('Their admin tokens are revoked.')
        ->assertSuccessful();
});

it('recovers only active people', function () {
    User::factory()->deactivated()->create(['email' => 'ada@example.com']);

    artisan('tarmac:recover', ['email' => 'ada@example.com'])->assertFailed();
    artisan('tarmac:recover', ['email' => 'nobody@example.com'])->assertFailed();
});

it('removes cards that have been in the trash for 30 days', function () {
    $old = Card::factory()->create(['deleted_at' => now()->subDays(30)]);
    $recent = Card::factory()->create(['deleted_at' => now()->subDays(29)]);
    $archived = Card::factory()->create(['archived_at' => now()->subYear()]);

    artisan('tarmac:purge-trash')->assertSuccessful();

    expect(Card::withTrashed()->orderBy('id')->pluck('id')->all())->toBe([$recent->id, $archived->id])
        ->and(Activity::sole())
        ->event->toBe(ActivityEvent::CardDeletedForGood)
        ->subject_id->toBe($old->id)
        ->subject_name->toBe($old->key)
        ->actor_id->toBeNull();
});

it('adds demo data on a local site only', function () {
    Storage::fake('local');
    expect(fn () => $this->seed(DatabaseSeeder::class))->toThrow(RuntimeException::class);
    expect(BoardList::count())->toBe(0);

    app()->detectEnvironment(fn (): string => 'local');
    Agent::factory()->create(['name' => 'builder']);
    Label::factory()->create(['name' => 'Bug']);
    $this->seed(DatabaseSeeder::class);

    expect(BoardList::count())->toBe(5)
        ->and(Card::count())->toBe(11)
        ->and(Card::query()->claimed()->count())->toBe(3)
        ->and(Card::query()->unblocked()->count())->toBe(10)
        ->and(Agent::query()->orderBy('name')->pluck('name')->all())->toEqualCanonicalizing(['builder', 'Reviewer'])
        ->and(Label::query()->orderBy('id')->pluck('name')->all())->toBe(['Bug', 'research', 'feature', 'docs']);
    expect(fn () => $this->seed(DatabaseSeeder::class))->toThrow(RuntimeException::class);
});

it('shows project icons, agent colours and pull requests in the demo data', function (StartingLists $lists) {
    Storage::fake('local');
    app()->detectEnvironment(fn (): string => 'local');
    app(CreateStartingLists::class)->handle($lists);

    $this->seed(DatabaseSeeder::class);

    $icons = Project::query()->orderBy('name')->pluck('icon_path', 'name');
    expect(User::count())->toBe(0)
        ->and($icons->keys()->all())->toBe(['Example app', 'Example website'])
        ->and(storedFiles())->toEqualCanonicalizing($icons->values()->all())
        ->and($icons->unique())->toHaveCount(2);
    expect(Project::all())->each(fn ($project) => $project
        ->icon_type->toBe(FileType::Png)
        ->icon_size->toBe(Storage::disk('local')->size($project->value->icon_path)));

    $claims = Card::query()->claimed()->with('claimant')->orderBy('id')->get()->mapWithKeys(fn (Card $card): array => [$card->title => [$card->claimant->name, $card->claimant->color]]);
    expect($claims->all())->toBe([
        'Show an error when the form fails to send' => ['Builder', Color::Teal],
        'Let people pay with a saved card' => ['Builder', Color::Teal],
        'Fix the time zone on reminders' => ['Reviewer', Color::Purple],
    ]);

    $pullRequests = CardLink::query()->with('card')->orderBy('id')->get()
        ->filter(fn (CardLink $link): bool => $link->pullRequestState() !== null)
        ->mapWithKeys(fn (CardLink $link): array => [$link->card->title => $link->pullRequestState()]);
    expect($pullRequests->all())->toBe([
        'Show an error when the form fails to send' => PullRequestState::Open,
        'Fix the time zone on reminders' => PullRequestState::Open,
        'Send a receipt after each payment' => PullRequestState::Merged,
    ]);
})->with(StartingLists::cases());

it('adds demo data to the coding lists', function () {
    Storage::fake('local');
    app()->detectEnvironment(fn (): string => 'local');
    app(CreateStartingLists::class)->handle(StartingLists::Coding);

    $this->seed(DatabaseSeeder::class);

    expect(BoardList::ordered()->withCount('cards')->pluck('cards_count', 'name')->all())->toBe([
        'Backlog' => 3,
        'To do' => 3,
        'Needs Attention' => 0,
        'In Progress' => 2,
        'PR' => 1,
        'Done' => 2,
    ]);
});

it('adds no demo data without the starting lists', function (array $names) {
    Storage::fake('local');
    app()->detectEnvironment(fn (): string => 'local');
    BoardList::factory()->count(count($names))->sequence(...array_map(fn (string $name): array => ['name' => $name], $names))->create();

    expect(fn () => $this->seed(DatabaseSeeder::class))->toThrow(RuntimeException::class, 'the lists that Tarmac starts with')
        ->and(Card::count())->toBe(0)
        ->and(storedFiles())->toBe([]);
})->with([
    'other lists' => [['Ideas']],
    'a mix of both sets' => [['Backlog', 'To do', 'In Progress', 'Review', 'Done']],
]);

it('cleans up the trash every day', function () {
    artisan('schedule:list')->assertSuccessful();

    $event = collect(app(Schedule::class)->events())->sole(fn (ScheduledEvent $event): bool => str_contains((string) $event->command, 'tarmac:purge-trash'));

    expect($event->expression)->toBe('0 0 * * *');
});

it('removes expired rows from the cache table every day', function () {
    config(['cache.default' => 'database']);
    Cache::put('old', 'text', 60);
    Cache::put('new', 'text', 7200);
    artisan('schedule:list')->assertSuccessful();
    travel(1)->hours();

    $event = collect(app(Schedule::class)->events())->sole(fn (ScheduledEvent $event): bool => $event->description === 'prune the cache table');
    expect($event->filtersPass(app()))->toBeTrue()->and($event->expression)->toBe('0 0 * * *');
    $event->run(app());

    expect(DB::table('cache')->pluck('key')->all())->toHaveCount(1)->{0}->toEndWith('new');
});
