<?php

declare(strict_types=1);

use App\Actions\Users\InviteUser;
use App\Actions\Users\ResendInvite;
use App\Enums\ActivityEvent;
use App\Enums\Role;
use App\Enums\UserStatus;
use App\Filament\Auth\AcceptInvite;
use App\Models\Activity;
use App\Models\User;
use App\Notifications\InviteNotification;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

use function Pest\Laravel\assertAuthenticatedAs;
use function Pest\Laravel\assertGuest;
use function Pest\Laravel\get;
use function Pest\Laravel\travel;
use function Pest\Livewire\livewire;

function inviteAda(Role $role = Role::Member): string
{
    return Str::afterLast((string) app(InviteUser::class)->handle(
        User::factory()->admin()->create(),
        'Ada',
        'Ada@Example.com',
        $role,
    ), '/');
}

function ada(): User
{
    return User::where('email', 'ada@example.com')->sole();
}

function acceptInvite(string $token)
{
    return livewire(AcceptInvite::class, ['token' => $token])
        ->fillForm(['name' => 'Ada L', 'password' => 'a-long-password', 'password_confirmation' => 'a-long-password'])
        ->call('accept');
}

it('creates an account from an invite and sends the person to set up two-factor login', function () {
    $token = inviteAda();

    get("/invite/{$token}")->assertOk()->assertSee('Create your account');
    acceptInvite($token)->assertHasNoFormErrors()->assertRedirect(url('/'));

    assertAuthenticatedAs(ada());
    expect(ada())
        ->name->toBe('Ada L')
        ->status->toBe(UserStatus::Active)
        ->role->toBe(Role::Member)
        ->invite_token_hash->toBeNull();
    get('/')->assertRedirect('/multi-factor-authentication/set-up');
});

it('refuses used, expired, replaced, cancelled and made-up links', function (Closure $spoil) {
    $token = inviteAda();
    $token = $spoil($token) ?? $token;
    $before = User::pluck('status', 'id');

    get("/invite/{$token}")->assertOk()->assertSee("This invite link doesn't work")->assertDontSee('Create your account');
    livewire(AcceptInvite::class, ['token' => $token])->call('accept');

    assertGuest();
    expect(User::pluck('status', 'id')->all())->toEqual($before->all());
})->with([
    'used' => function (string $token): void {
        acceptInvite($token);
        auth()->logout();
    },
    'expired' => function (): void {
        travel(72)->hours();
    },
    'replaced' => function (): void {
        app(ResendInvite::class)->handle(User::firstWhere('role', Role::Admin), ada());
    },
    'cancelled' => function (): void {
        ada()->delete();
    },
    'made up' => fn (): string => 'tarmac_invite_nope',
    'stored hash' => fn (): string => (string) ada()->invite_token_hash,
]);

it('refuses a link that stops working while the form is open', function () {
    $page = livewire(AcceptInvite::class, ['token' => inviteAda()])
        ->fillForm(['name' => 'Ada', 'password' => 'a-long-password', 'password_confirmation' => 'a-long-password']);
    ada()->delete();

    $page->call('accept')->assertSee("This invite link doesn't work");

    assertGuest();
    expect(User::count())->toBe(1);
});

it('works until just before 72 hours', function () {
    $token = inviteAda();
    travel(71)->hours();

    acceptInvite($token)->assertHasNoFormErrors();

    expect(ada()->isActive())->toBeTrue();
});

it('stores only a hash of the link', function () {
    $token = inviteAda();

    expect($token)->toStartWith('tarmac_invite_')
        ->and(ada()->invite_token_hash)->toBe(hash('sha256', $token))
        ->and((string) json_encode(Activity::all()))->not->toContain($token);
});

it('emails the link instead of showing it when email is set up', function () {
    config(['tarmac.sends_email' => true]);
    Notification::fake();

    expect(app(InviteUser::class)->handle(User::factory()->admin()->create(), 'Ada', 'ada@example.com', Role::Member))->toBeNull();

    Notification::assertSentTo(ada(), InviteNotification::class, function (InviteNotification $notification) {
        $token = Str::afterLast($notification->link, '/');

        return ada()->invite_token_hash === hash('sha256', $token)
            && $notification->toMail(ada())->actionUrl === $notification->link
            && ! $notification instanceof ShouldQueue;
    });
});

it('never turns a name into a link in the email', function () {
    $name = 'Ada [Sign in](https://evil.example/a) ![x](https://evil.example/b) <https://evil.example/c> <a href="https://evil.example/d">x</a>';
    $html = (string) (new InviteNotification('https://example.com/invite/a', $name))->toMail(new User(['name' => $name]))->render();

    $elements = HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelectorAll('[href], [src]');
    $addresses = array_map(fn (Element $element): ?string => $element->getAttribute('href') ?? $element->getAttribute('src'), iterator_to_array($elements));
    expect($addresses)->toContain('https://example.com/invite/a')
        ->and(implode(' ', $addresses))->not->toContain('evil')
        ->and($html)->toContain('Ada [Sign in](https://evil.example/a)');
});

it('hands the link to the admin when the email fails', function () {
    config(['tarmac.sends_email' => true, 'mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 1]);

    expect(app(InviteUser::class)->handle(User::factory()->admin()->create(), 'Ada', 'ada@example.com', Role::Member))
        ->toContain('/invite/tarmac_invite_');
});

it('asks for a password of 12 characters', function () {
    livewire(AcceptInvite::class, ['token' => inviteAda()])
        ->fillForm(['name' => 'Ada', 'password' => 'short', 'password_confirmation' => 'short'])
        ->call('accept')
        ->assertHasFormErrors(['password']);

    expect(ada()->status)->toBe(UserStatus::Invited);
});

it('limits how often invite links can be tried', function () {
    foreach (range(1, 30) as $ignored) {
        get('/invite/nope')->assertOk();
    }

    get('/invite/nope')->assertTooManyRequests();
});

it('does not let an invited person in', function () {
    inviteAda();

    expect(auth()->attempt(['email' => 'ada@example.com', 'password' => '']))->toBeFalse();
    auth()->login(ada());
    get('/')->assertRedirect('/login');
});

it('has no other way to make an account', function () {
    $names = collect(Route::getRoutes()->getRoutes())->map->getName()->filter();

    expect($names)->not->toContain('filament.app.auth.register');
    get('/register')->assertNotFound();
});

it('records the invite and its acceptance', function () {
    acceptInvite(inviteAda(Role::Admin));

    expect(Activity::orderBy('id')->pluck('event')->all())->toBe([ActivityEvent::UserInvited, ActivityEvent::InviteAccepted])
        ->and(Activity::first()->properties)->toEqual(['email' => 'ada@example.com', 'role' => 'admin']);
});

it('limits how often the invite form can be sent', function () {
    $token = inviteAda();
    $page = livewire(AcceptInvite::class, ['token' => $token]);

    foreach (range(1, 10) as $ignored) {
        $page->call('accept')->assertHasFormErrors(['password']);
    }

    $page->fillForm(['name' => 'Ada', 'password' => 'a-long-password', 'password_confirmation' => 'a-long-password'])->call('accept');

    expect(ada()->status)->toBe(UserStatus::Invited);
});

it('takes no file uploads from strangers', function () {
    livewire(AcceptInvite::class, ['token' => 'nope'])
        ->call('_startUpload', 'data.name', [['name' => 'a.txt', 'size' => 10, 'type' => 'text/plain']], false)
        ->assertNotDispatched('upload:generatedSignedUrl');
});

it('never falls back to writing emails to the log', function () {
    expect(config('mail.mailers.failover.mailers'))->not->toContain('log');
});
