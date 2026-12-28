<?php

declare(strict_types=1);

use App\Actions\Users\DeactivateUser;
use App\Actions\Users\ReactivateUser;
use App\Actions\Users\ResetTwoFactor;
use App\Enums\ActivityEvent;
use App\Enums\UserStatus;
use App\Filament\Auth\EditProfile;
use App\Filament\Auth\Login;
use App\Filament\Auth\RequestPasswordReset;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Http\Middleware\Authenticate;
use App\Models\Activity;
use App\Models\User;
use App\Notifications\ResetPasswordNotification;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Auth\Pages\PasswordReset\ResetPassword;
use Filament\Notifications\Notification as FilamentNotification;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\assertAuthenticatedAs;
use function Pest\Laravel\assertGuest;
use function Pest\Laravel\get;
use function Pest\Laravel\travel;
use function Pest\Livewire\livewire;

function signIn(User $user, string $password = 'password')
{
    return livewire(Login::class)
        ->fillForm(['email' => $user->email, 'password' => $password])
        ->call('authenticate');
}

/** Clears the limit for the test's IP address, as if each try came from a new one. */
function fromAnotherAddress(): void
{
    RateLimiter::clear('livewire-rate-limiter:'.sha1(Login::class.'|authenticate|127.0.0.1'));
}

/** Sends the browser's own request for a Livewire call on a page that is already open. */
function callOpenPage(string $html, string $component)
{
    preg_match_all('/wire:snapshot="([^"]+)"/', $html, $matches);
    $snapshot = collect($matches[1])
        ->map(fn (string $snapshot): string => html_entity_decode($snapshot, ENT_QUOTES))
        ->first(fn (string $snapshot): bool => json_decode($snapshot, true)['memo']['name'] === $component);

    expect($snapshot)->not->toBeNull();

    // Every real request starts without what the last one left in memory.
    app('livewire')->flushState();

    return test()->withHeaders(['X-Livewire' => '1'])->postJson(app('livewire')->getUpdateUri(), [
        'components' => [[
            'snapshot' => $snapshot,
            'updates' => [],
            'calls' => [['path' => '', 'method' => '$refresh', 'params' => [], 'metadata' => []]],
        ]],
    ]);
}

it('asks for the code before signing in', function () {
    $user = User::factory()->create();

    $page = signIn($user)->assertHasNoFormErrors();
    assertGuest();

    $page->fillForm(['app' => ['code' => app(AppAuthentication::class)->getCurrentCode($user)]], 'multiFactorChallengeForm')
        ->call('authenticate');
    assertAuthenticatedAs($user);
});

it('keeps people without two-factor login on its setup page', function () {
    actingAs(User::factory()->admin()->withoutTwoFactor()->create());

    $pages = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route) => in_array('GET', $route->methods(), true)
            && str_starts_with((string) $route->getName(), 'filament.app.')
            && ! str_starts_with((string) $route->getName(), 'filament.app.auth.multi-factor')
            && $route->parameterNames() === []
            && in_array(Authenticate::class, $route->gatherMiddleware(), true));

    expect($pages->count())->toBeGreaterThanOrEqual(3);

    foreach ($pages as $route) {
        get($route->uri())->assertRedirect('/multi-factor-authentication/set-up');
    }

    get('/multi-factor-authentication/set-up')->assertOk();
});

it('throttles wrong passwords by account, from any address', function () {
    $user = User::factory()->withoutTwoFactor()->create();
    $other = User::factory()->withoutTwoFactor()->create();

    foreach (range(1, 10) as $ignored) {
        fromAnotherAddress();
        signIn($user, 'wrong')->assertHasFormErrors(['email']);
    }

    fromAnotherAddress();
    signIn($user);
    assertGuest();

    fromAnotherAddress();
    signIn($other);
    assertAuthenticatedAs($other);
    auth()->logout();

    travel(16)->minutes();
    signIn($user);
    assertAuthenticatedAs($user);
});

it('throttles wrong passwords by address, across accounts', function () {
    foreach (range(1, 5) as $ignored) {
        signIn(User::factory()->create(), 'wrong')->assertHasFormErrors(['email']);
    }

    signIn(User::factory()->withoutTwoFactor()->create())->assertHasNoFormErrors()->assertNotified();
    assertGuest();
});

it('refuses deactivated people with the same answer as a wrong password', function () {
    signIn(User::factory()->deactivated()->create())->assertHasFormErrors(['email']);

    assertGuest();
});

it('ignores the case of the address', function () {
    $user = User::factory()->withoutTwoFactor()->create(['email' => 'Ada@Example.com']);

    livewire(Login::class)->fillForm(['email' => 'ADA@example.COM', 'password' => 'password'])->call('authenticate');

    assertAuthenticatedAs($user);
});

it('ends an open session on the next page load', function (Closure $change) {
    $user = User::factory()->create();
    auth()->login($user);
    get('/')->assertOk();

    $change($user);
    auth()->forgetGuards();

    get('/')->assertRedirect('/login');
    assertGuest();
})->with([
    'deactivated' => fn (User $user) => $user->forceFill(['status' => UserStatus::Deactivated])->save(),
    'two-factor login reset' => fn (User $user) => app(ResetTwoFactor::class)->handle(User::factory()->admin()->create(), $user),
]);

it('ends an open session on the next Livewire call', function () {
    $user = User::factory()->admin()->create();
    auth()->login($user);
    $html = (string) get('/users')->assertOk()->getContent();
    callOpenPage($html, ListUsers::class)->assertOk();

    User::whereKey($user->id)->update(['status' => UserStatus::Deactivated]);
    auth()->forgetGuards();

    callOpenPage($html, ListUsers::class)->assertUnauthorized();
    assertGuest();
});

it('stops open pages when two-factor login is turned off', function () {
    $user = User::factory()->admin()->create();
    auth()->login($user);
    $html = (string) get('/users')->getContent();

    $user->saveAppAuthenticationSecret(null);
    auth()->forgetGuards();

    callOpenPage($html, ListUsers::class)->assertRedirect('/multi-factor-authentication/set-up');
});

it('does not revive an old session when the person is reactivated', function (bool $usedBefore) {
    $user = User::factory()->create();
    $admin = User::factory()->admin()->create();
    auth()->login($user);

    if ($usedBefore) {
        get('/')->assertOk();
    }

    app(DeactivateUser::class)->handle($admin, $user);
    app(ReactivateUser::class)->handle($admin, $user);
    auth()->forgetGuards();

    get('/')->assertRedirect('/login');
})->with(['used since signing in' => true, 'not used yet' => false]);

it('does not sign a deactivated person back in from a remembered browser', function () {
    $user = User::factory()->create();
    auth()->login($user, remember: true);
    $token = $user->fresh()->remember_token;

    app(DeactivateUser::class)->handle(User::factory()->admin()->create(), $user);

    expect($user->fresh()->remember_token)->not->toBe($token);
});

it('emails a reset link and encrypts it in the queue', function () {
    config(['tarmac.sends_email' => true]);
    Notification::fake();
    $user = User::factory()->create();

    livewire(RequestPasswordReset::class)->fillForm(['email' => strtoupper($user->email)])->call('request')->assertNotified();

    Notification::assertSentTo($user, ResetPasswordNotification::class, fn ($notification) => $notification instanceof ShouldBeEncrypted);
});

it('answers a reset request the same whether or not the account exists', function () {
    config(['tarmac.sends_email' => true]);
    Notification::fake();
    $answers = collect([User::factory()->create()->email, User::factory()->deactivated()->create()->email, 'nobody@example.com'])
        ->map(function (string $email) {
            RateLimiter::clear('livewire-rate-limiter:'.sha1(RequestPasswordReset::class.'|request|127.0.0.1'));
            $page = livewire(RequestPasswordReset::class)->fillForm(['email' => $email])->call('request');
            $page->assertNotified(__(Password::RESET_LINK_SENT));

            return $page->get('data');
        });

    expect($answers[1])->toBe($answers[0])
        ->and($answers[2])->toBe($answers[0]);
});

it('never makes a reset link when email is not set up', function () {
    livewire(RequestPasswordReset::class)
        ->fillForm(['email' => User::factory()->create()->email])
        ->call('request')
        ->assertNotified("This site can't send email");

    expect(DB::table('password_reset_tokens')->count())->toBe(0);
});

it('resets a password and records it', function () {
    $user = User::factory()->create();

    livewire(ResetPassword::class, ['email' => $user->email, 'token' => Password::createToken($user)])
        ->fillForm(['password' => 'a-new-long-password', 'passwordConfirmation' => 'a-new-long-password'])
        ->call('resetPassword')
        ->assertHasNoFormErrors();

    expect(Hash::check('a-new-long-password', $user->fresh()->password))->toBeTrue()
        ->and(Activity::sole()->event)->toBe(ActivityEvent::UserPasswordReset);
});

it('changes a name and password from the profile page', function () {
    $user = User::factory()->create(['name' => 'Ada']);
    actingAs($user);
    get('/profile')->assertOk();

    livewire(EditProfile::class)
        ->fillForm(['name' => 'Ada L', 'password' => 'a-new-long-password', 'passwordConfirmation' => 'a-new-long-password', 'currentPassword' => 'wrong'])
        ->call('save')
        ->assertHasFormErrors(['currentPassword'])
        ->fillForm(['name' => 'Ada L', 'password' => 'a-new-long-password', 'passwordConfirmation' => 'a-new-long-password', 'currentPassword' => 'password'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(Hash::check('a-new-long-password', $user->fresh()->password))->toBeTrue()
        ->and(Activity::orderBy('id')->pluck('event')->all())->toBe([ActivityEvent::UserRenamed, ActivityEvent::UserPasswordChanged])
        ->and((string) json_encode(Activity::all()))->not->toContain($user->fresh()->password);
});

it('stops checking the current password on the profile page after ten wrong ones', function () {
    $user = User::factory()->create();
    actingAs($user);
    $page = livewire(EditProfile::class);
    $save = function (string $password) use ($page): void {
        travel(61)->seconds();
        $page->fillForm(['name' => 'Ada', 'password' => 'a-new-long-password', 'passwordConfirmation' => 'a-new-long-password', 'currentPassword' => $password])->call('save');
    };

    foreach (range(1, 10) as $ignored) {
        $save('wrong');
    }

    $save('password');
    $page->assertHasFormErrors(['currentPassword']);
    expect(Hash::check('password', $user->fresh()->password))->toBeTrue();
});

it('stores the two-factor secret encrypted and records changes to it', function () {
    $user = User::factory()->withoutTwoFactor()->create();
    $provider = app(AppAuthentication::class)->recoverable();
    $provider->saveSecret($user, 'BBBBBBBBBBBBBBBB');
    $provider->saveRecoveryCodes($user, ['one', 'two']);
    $provider->verifyRecoveryCode('one', $user);

    $row = DB::table('users')->find($user->id);

    expect($row->app_authentication_secret)->not->toContain('BBBB')
        ->and($user->fresh()->app_authentication_secret)->toBe('BBBBBBBBBBBBBBBB')
        ->and($user->fresh()->app_authentication_recovery_codes)->toHaveCount(1)
        ->and(Activity::orderBy('id')->pluck('event')->all())->toBe([ActivityEvent::TwoFactorEnabled, ActivityEvent::RecoveryCodeUsed]);
});

it('counts every spelling MySQL accepts for an address as one account', function () {
    $user = User::factory()->withoutTwoFactor()->create(['email' => 'ada@example.com']);

    foreach (range(1, 10) as $ignored) {
        fromAnotherAddress();
        signIn($user, 'wrong');
    }

    fromAnotherAddress();
    livewire(Login::class)->fillForm(['email' => 'àda@example.com', 'password' => 'password'])->call('authenticate');

    assertGuest();
})->skip(fn (): bool => DB::getDriverName() !== 'mysql', 'SQLite tells the spellings apart.');

it('limits password reset requests', function () {
    config(['tarmac.sends_email' => true]);
    Notification::fake();
    $users = User::factory()->count(3)->create();

    foreach ($users as $user) {
        livewire(RequestPasswordReset::class)->fillForm(['email' => $user->email])->call('request');
    }

    Notification::assertSentTo($users[1], ResetPasswordNotification::class);
    Notification::assertNotSentTo($users[2], ResetPasswordNotification::class);
});

it('stops accepting codes after ten wrong ones, from any address and in any order', function () {
    $user = User::factory()->create();
    $page = signIn($user);
    $enter = function (string $code) use ($page): void {
        travel(61)->seconds();
        // Changing the form makes Filament treat the code as a new sign-in.
        $page->set('data.remember', ! $page->get('data.remember'))
            ->fillForm(['app' => ['code' => $code]], 'multiFactorChallengeForm')
            ->call('authenticate');
    };

    foreach (range(1, 10) as $ignored) {
        $enter('000000');
    }

    expect(Activity::sole())->event->toBe(ActivityEvent::TwoFactorLocked)->subject_id->toBe($user->id);

    $enter(app(AppAuthentication::class)->getCurrentCode($user));
    assertGuest();
    $page->assertHasNoErrors()->assertNotified(FilamentNotification::make()->title('Too many login attempts')->body('Try again in 5 minutes.')->danger());

    travel(16)->minutes();
    $enter(app(AppAuthentication::class)->getCurrentCode($user));
    assertAuthenticatedAs($user);
});

it('ends everything else that acts as the person when the password changes', function (Closure $change) {
    $user = User::factory()->admin()->create();
    $app = connectApp($user);
    [, $adminToken] = makeAdminToken($user);
    $resetToken = Password::createToken($user);
    config(['tarmac.admin_mcp' => true]);
    callMcp($app['access'])->assertOk();
    callMcp($adminToken, path: '/mcp/admin')->assertOk();

    $change($user, $resetToken);

    callMcp($app['access'])->assertUnauthorized();
    askForToken($app['app']->client_id, ['grant_type' => 'refresh_token', 'refresh_token' => $app['refresh']])->assertBadRequest();
    callMcp($adminToken, path: '/mcp/admin')->assertUnauthorized();
    expect(Hash::check('a-new-long-password', $user->fresh()->password))->toBeTrue()
        ->and(Password::tokenExists($user->fresh(), $resetToken))->toBeFalse();
})->with([
    'by email' => fn (User $user, string $token) => livewire(ResetPassword::class, ['email' => $user->email, 'token' => $token])
        ->fillForm(['password' => 'a-new-long-password', 'passwordConfirmation' => 'a-new-long-password'])
        ->call('resetPassword')
        ->assertHasNoFormErrors(),
    'in the profile' => function (User $user) {
        actingAs($user);
        livewire(EditProfile::class)
            ->fillForm(['name' => $user->name, 'password' => 'a-new-long-password', 'passwordConfirmation' => 'a-new-long-password', 'currentPassword' => 'password'])
            ->call('save')
            ->assertHasNoFormErrors();
    },
]);
