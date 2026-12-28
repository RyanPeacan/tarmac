<?php

declare(strict_types=1);

use App\Actions\Tokens\CreateToken;
use App\Actions\Tokens\ReplaceToken;
use App\Actions\Tokens\UpdateToken;
use App\Actions\Users\CancelInvite;
use App\Actions\Users\ChangeUserRole;
use App\Actions\Users\DeactivateUser;
use App\Actions\Users\InviteUser;
use App\Actions\Users\ReactivateUser;
use App\Actions\Users\RecoverUser;
use App\Actions\Users\ResendInvite;
use App\Actions\Users\ResetTwoFactor;
use App\Actions\Users\SetProjectLimits;
use App\Actions\Users\UpdateProfile;
use App\Actions\Webhooks\CreateWebhook;
use App\Actions\Webhooks\UpdateWebhook;
use App\Enums\ActivityEvent;
use App\Enums\Role;
use App\Enums\TokenLifetime;
use App\Enums\UserStatus;
use App\Exceptions\LastAdminException;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Models\Activity;
use App\Models\Agent;
use App\Models\McpClient;
use App\Models\User;
use App\Models\Webhook;
use Filament\Actions\Testing\TestAction;
use Illuminate\Auth\Access\AuthorizationException;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Livewire\livewire;

function invited(): User
{
    return User::factory()->withoutTwoFactor()->create(['status' => UserStatus::Invited, 'password' => null]);
}

it('keeps members off the Users screen', function () {
    actingAs(User::factory()->create());

    get('/users')->assertForbidden();
    get('/')->assertOk()->assertDontSee(url('/users'));
    livewire(ListUsers::class)->assertForbidden();
});

it('stops an open Users screen when the admin is demoted', function () {
    $admin = User::factory()->admin()->create();
    actingAs($admin);
    $page = livewire(ListUsers::class)->assertOk();

    $admin->forceFill(['role' => Role::Member])->save();

    $page->call('$refresh')->assertForbidden();
});

it('refuses every change by a member or a deactivated admin', function (Closure $change) {
    $user = User::factory()->create();

    foreach ([User::factory()->create(), User::factory()->admin()->deactivated()->create()] as $actor) {
        expect(fn () => $change($actor, $user))->toThrow(AuthorizationException::class);
    }

    expect(Activity::count())->toBe(0);
})->with([
    'invite' => fn (User $actor, User $user) => app(InviteUser::class)->handle($actor, 'Ada', 'ada@example.com', Role::Member),
    'resend' => fn (User $actor, User $user) => app(ResendInvite::class)->handle($actor, invited()),
    'cancel' => fn (User $actor, User $user) => app(CancelInvite::class)->handle($actor, invited()),
    'deactivate' => fn (User $actor, User $user) => app(DeactivateUser::class)->handle($actor, $user),
    'reactivate' => fn (User $actor, User $user) => app(ReactivateUser::class)->handle($actor, User::factory()->deactivated()->create()),
    'change role' => fn (User $actor, User $user) => app(ChangeUserRole::class)->handle($actor, $user, Role::Admin),
    'reset two-factor' => fn (User $actor, User $user) => app(ResetTwoFactor::class)->handle($actor, $user),
]);

it('gives nobody access for an admin whose session ended meanwhile', function (Closure $end) {
    $admin = User::factory()->admin()->create();
    $signedIn = $admin->fresh();
    $end($admin);
    [$client] = makeToken([Agent::factory()->create()], isReadOnly: true);
    $member = User::factory()->create();
    $limited = limitedTo();
    $deactivated = User::factory()->deactivated()->create();
    $invited = invited();
    $webhook = Webhook::factory()->create();
    $counts = fn (): array => [User::count(), McpClient::count(), Webhook::count(), Activity::count()];
    $before = $counts();
    $changes = [
        fn () => app(CreateToken::class)->handle($signedIn, 'Mine', [], null, false, TokenLifetime::Year),
        fn () => app(ReplaceToken::class)->handle($signedIn, $client, TokenLifetime::Year),
        fn () => app(UpdateToken::class)->handle($signedIn, $client, 'Mine', [], null, false),
        fn () => app(InviteUser::class)->handle($signedIn, 'Eve', 'eve@example.com', Role::Admin),
        fn () => app(ResendInvite::class)->handle($signedIn, $invited),
        fn () => app(ChangeUserRole::class)->handle($signedIn, $member, Role::Admin),
        fn () => app(SetProjectLimits::class)->handle($signedIn, $limited, null),
        fn () => app(ReactivateUser::class)->handle($signedIn, $deactivated),
        fn () => app(ResetTwoFactor::class)->handle($signedIn, $member),
        fn () => app(CreateWebhook::class)->handle($signedIn, 'Mine', 'https://example.com/a', [], [], null, isAddressChecked: true),
        fn () => app(UpdateWebhook::class)->handle($signedIn, $webhook, 'Mine', 'https://example.com/a', [], [], null, isAddressChecked: true),
    ];

    foreach ($changes as $change) {
        expect($change)->toThrow(AuthorizationException::class);
    }

    expect($counts())->toBe($before)
        ->and($client->fresh()->is_read_only)->toBeTrue()
        ->and($invited->fresh()->invite_token_hash)->toBe($invited->invite_token_hash)
        ->and($webhook->fresh()->address)->toBe($webhook->address);
})->with([
    'deactivated' => fn (User $user) => app(DeactivateUser::class)->handle(User::factory()->admin()->create(), $user),
    'no longer an admin' => fn (User $user) => app(ChangeUserRole::class)->handle(User::factory()->admin()->create(), $user, Role::Member),
    'password changed' => fn (User $user) => app(UpdateProfile::class)->handle($user, $user->name, 'a-new-long-password'),
]);

it('keeps no password, two-factor secret or recovery codes from a session that ended meanwhile', function (Closure $end) {
    $user = User::factory()->admin()->create();
    $signedIn = $user->fresh();
    $end($user);
    $after = $user->fresh();
    $changes = [
        fn () => app(UpdateProfile::class)->handle($signedIn, 'Eve', 'attacker-password'),
        fn () => $signedIn->saveAppAuthenticationSecret('BBBBBBBBBBBBBBBB'),
        fn () => $signedIn->saveAppAuthenticationRecoveryCodes(['one', 'two']),
    ];

    foreach ($changes as $change) {
        expect($change)->toThrow(AuthorizationException::class);
    }

    expect($user->fresh()->getAttributes())->toBe($after->getAttributes());
})->with([
    'recovered' => fn (User $user) => app(RecoverUser::class)->handle($user, 'a-new-long-password'),
    'two-factor reset' => fn (User $user) => app(ResetTwoFactor::class)->handle(User::factory()->admin()->create(), $user),
    'password changed' => fn (User $user) => app(UpdateProfile::class)->handle($user, $user->name, 'a-new-long-password'),
    'deactivated and back' => function (User $user): void {
        $other = User::factory()->admin()->create();
        app(DeactivateUser::class)->handle($other, $user);
        app(ReactivateUser::class)->handle($other, $user);
    },
]);

it('never loses the last active admin', function () {
    $admin = User::factory()->admin()->create();
    User::factory()->admin()->deactivated()->create();
    User::factory()->admin()->create(['status' => UserStatus::Invited]);

    expect(fn () => app(DeactivateUser::class)->handle($admin, $admin))->toThrow(LastAdminException::class)
        ->and(fn () => app(ChangeUserRole::class)->handle($admin, $admin, Role::Member))->toThrow(LastAdminException::class)
        ->and(fn () => app(CancelInvite::class)->handle($admin, $admin))->toThrow(AuthorizationException::class)
        ->and($admin->fresh()->isAdmin())->toBeTrue()
        ->and(Activity::count())->toBe(0);
});

it('explains on the screen why the last admin stays', function () {
    $admin = User::factory()->admin()->create();
    actingAs($admin);

    livewire(ListUsers::class)
        ->callAction(TestAction::make('deactivate')->table($admin))
        ->assertNotified('This is the last active admin. Make someone else an admin first.')
        ->callAction(TestAction::make('makeMember')->table($admin), ['your_password' => 'password'])
        ->assertNotified('This is the last active admin. Make someone else an admin first.');

    expect($admin->fresh()->isAdmin())->toBeTrue();
});

it('manages people from the screen and records each change', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create();
    actingAs($admin);
    $page = livewire(ListUsers::class);

    $page->callAction(TestAction::make('makeAdmin')->table($user), ['your_password' => 'password'])->assertHasNoFormErrors();
    expect($user->fresh())->role->toBe(Role::Admin)->session_version->toBe(2);

    $page->callAction(TestAction::make('resetTwoFactor')->table($user), ['your_password' => 'password'])->assertHasNoFormErrors();
    expect($user->fresh())->app_authentication_secret->toBeNull()->session_version->toBe(3);

    $page->callAction(TestAction::make('deactivate')->table($user));
    expect($user->fresh())->status->toBe(UserStatus::Deactivated)->session_version->toBe(4);

    $page->callAction(TestAction::make('reactivate')->table($user));
    expect($user->fresh()->status)->toBe(UserStatus::Active);

    expect(Activity::orderBy('id')->pluck('event')->all())->toBe([
        ActivityEvent::UserRoleChanged,
        ActivityEvent::TwoFactorReset,
        ActivityEvent::UserDeactivated,
        ActivityEvent::UserReactivated,
    ])->and(Activity::first())
        ->actor_id->toBe($admin->id)
        ->subject_id->toBe($user->id)
        ->properties->toEqual(['from' => 'member', 'to' => 'admin']);
});

it('asks for the password again before sensitive changes', function (string $action) {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create();
    actingAs($admin);
    $page = livewire(ListUsers::class);

    foreach (range(1, 10) as $ignored) {
        $page->callAction(TestAction::make($action)->table($user), ['your_password' => 'wrong'])
            ->assertHasFormErrors(['your_password' => 'That password is wrong.'])
            ->unmountAction();
    }

    $page->callAction(TestAction::make($action)->table($user), ['your_password' => 'password'])
        ->assertHasFormErrors(['your_password' => 'Too many wrong passwords. Try again in 15 minutes.']);

    expect($user->fresh())->role->toBe(Role::Member)->app_authentication_secret->not->toBeNull();
})->with(['makeAdmin', 'resetTwoFactor']);

it('invites a member and shows the link once', function () {
    actingAs(User::factory()->admin()->create());

    $page = livewire(ListUsers::class)
        ->callAction('invite', ['name' => 'Ada', 'email' => 'Ada@Example.com', 'role' => Role::Member])
        ->assertHasNoFormErrors()
        ->assertActionMounted('secret');

    expect($page->instance()->mountedActions[0]['data']['link'])->toContain('/invite/tarmac_invite_');
    $page->unmountAction()->assertDontSee('tarmac_invite_');
    expect(User::firstWhere('email', 'ada@example.com')->status)->toBe(UserStatus::Invited);

    $page->callAction('invite', ['name' => 'Ada', 'email' => 'ADA@example.com', 'role' => Role::Member])
        ->assertHasFormErrors(['email']);
});

it('asks for the password before inviting an admin', function () {
    actingAs(User::factory()->admin()->create());

    livewire(ListUsers::class)
        ->callAction('invite', ['name' => 'Ada', 'email' => 'ada@example.com', 'role' => Role::Admin])
        ->assertHasFormErrors(['your_password']);

    expect(User::count())->toBe(1);
});

it('resends and cancels an invite', function () {
    actingAs(User::factory()->admin()->create());
    $user = invited();

    livewire(ListUsers::class)
        ->callAction(TestAction::make('resendInvite')->table($user))
        ->assertActionMounted('secret')
        ->unmountAction()
        ->callAction(TestAction::make('cancelInvite')->table($user));

    expect($user->fresh())->toBeNull()
        ->and(Activity::orderBy('id')->pluck('event')->all())->toBe([ActivityEvent::InviteResent, ActivityEvent::InviteCancelled])
        ->and(Activity::first()->subject_name)->toBe($user->name);
});

it('asks for the password before showing a new link for an invited admin', function () {
    actingAs(User::factory()->admin()->create());
    $user = invited();
    $user->forceFill(['role' => Role::Admin])->save();

    livewire(ListUsers::class)
        ->callAction(TestAction::make('resendInvite')->table($user))
        ->assertHasFormErrors(['your_password']);

    expect($user->fresh()->invite_token_hash)->toBeNull();
});

it('never does the opposite of the role change that was confirmed', function () {
    $user = User::factory()->create();
    actingAs(User::factory()->admin()->create());
    $page = livewire(ListUsers::class)->mountAction(TestAction::make('makeAdmin')->table($user));

    $user->forceFill(['role' => Role::Admin])->save();
    $page->fillForm(['your_password' => 'password'])->callMountedAction();

    expect($user->fresh()->role)->toBe(Role::Admin);
});

it('escapes names in notifications', function () {
    $user = User::factory()->create(['name' => '<a href="https://evil.example.com">Sign in</a>']);
    actingAs(User::factory()->admin()->create());

    livewire(ListUsers::class)
        ->callAction(TestAction::make('deactivate')->table($user))
        ->assertNotified(e("{$user->name} can't sign in any more"));
});

it('never opens the invite link dialog from a link', function (string $action) {
    actingAs(User::factory()->admin()->create());

    $page = Livewire::withQueryParams(['action' => $action, 'actionArguments' => ['link' => 'https://evil.example.com/invite/x']])
        ->test(ListUsers::class)
        ->call('mountDefaultActions');

    expect($page->get('mountedActions'))->toBe([]);
})->with(['secret', 'inviteLink']);
