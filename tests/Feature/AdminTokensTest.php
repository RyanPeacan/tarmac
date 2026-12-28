<?php

declare(strict_types=1);

use App\Actions\AdminTokens\CreateAdminToken;
use App\Actions\AdminTokens\ReplaceAdminToken;
use App\Actions\AdminTokens\RevokeAdminToken;
use App\Actions\AdminTokens\UpdateAdminToken;
use App\Actions\Users\ChangeUserRole;
use App\Actions\Users\DeactivateUser;
use App\Actions\Users\UpdateProfile;
use App\Enums\ActivityEvent;
use App\Enums\AdminTokenLifetime;
use App\Enums\Role;
use App\Filament\Resources\AdminTokens\Pages\ListAdminTokens;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Models\Activity;
use App\Models\AdminToken;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\travel;
use function Pest\Livewire\livewire;

beforeEach(function () {
    config(['tarmac.admin_mcp' => true]);
    actingAs($this->admin = User::factory()->admin()->create(['name' => 'Ada']));
});

it('keeps members away from the screen and its actions', function () {
    $member = User::factory()->create();
    [$token] = makeAdminToken($this->admin);

    foreach ([
        fn () => app(CreateAdminToken::class)->handle($member, 'Mine', [], AdminTokenLifetime::Day),
        fn () => app(UpdateAdminToken::class)->handle($member, $token, 'Mine', []),
        fn () => app(ReplaceAdminToken::class)->handle($member, $token, AdminTokenLifetime::Day),
        fn () => app(RevokeAdminToken::class)->handle($member, $token),
    ] as $change) {
        expect($change)->toThrow(AuthorizationException::class);
    }

    actingAs($member);
    get('/tokens/admin')->assertForbidden();
});

it('is only there while the server is on', function () {
    get('/tokens')->assertOk()->assertSee('/tokens/admin');
    get('/tokens/admin')->assertOk()->assertSee('Admin tokens')->assertSee('No admin tokens yet');

    config(['tarmac.admin_mcp' => false]);
    get('/tokens')->assertOk()->assertDontSee('/tokens/admin');
    get('/tokens/admin')->assertForbidden();
});

it('creates a token and shows it once', function () {
    $page = livewire(ListAdminTokens::class)
        ->callAction('create', ['name' => 'Ops agent', 'allowed_ips' => "203.0.113.4\n 2001:db8::/32,203.0.113.4 ", 'lifetime' => 7, 'your_password' => 'password'])
        ->assertHasNoFormErrors()
        ->assertActionMounted('secret');
    ['secret' => $secret, 'address' => $address] = $page->instance()->mountedActions[0]['data'];

    $token = AdminToken::sole();
    expect($secret)->toStartWith('tarmac_admin_')
        ->and($address)->toBe(url('/mcp/admin'))
        ->and($token)->name->toBe('Ops agent')->user_id->toBe($this->admin->id)->allowed_ips->toBe(['203.0.113.4', '2001:db8::/32'])
        ->and((int) round(now()->diffInDays($token->token->expires_at)))->toBe(7)
        ->and(Activity::sole())->event->toBe(ActivityEvent::TokenCreated)->detail()->toBe('Admin token · 203.0.113.4, 2001:db8::/32');

    $secretPart = substr($secret, strlen('tarmac_admin_'), -8);
    $stored = collect(Schema::getTableListing(Schema::getCurrentSchemaName(), schemaQualified: false))
        ->map(fn (string $table): string => DB::table($table)->get()->toJson())
        ->implode('');
    expect($stored)->toContain('Ops agent')->not->toContain($secretPart);

    $page->call('unmountAction')->assertDontSee($secretPart);
    get('/tokens/admin')->assertOk()->assertSee('tarmac_admin_…'.substr($secret, -4))->assertDontSee($secretPart);
});

it('refuses what isn\'t an IP address or range', function (string $ip) {
    livewire(ListAdminTokens::class)
        ->callAction('create', ['name' => 'Ops', 'allowed_ips' => "203.0.113.4\n{$ip}", 'your_password' => 'password'])
        ->assertHasFormErrors(['allowed_ips']);

    expect(AdminToken::count())->toBe(0);
})->with(['example.com', '203.0.113', '203.0.113.0/33', '2001:db8::/129', '203.0.113.0/', '203.0.113.0/-1', '203.0.113.0/8/8']);

it('asks for the password before creating, changing or replacing a token', function () {
    [$token] = makeAdminToken($this->admin);
    $id = $token->token->id;

    livewire(ListAdminTokens::class)->callAction('create', ['name' => 'Mine', 'your_password' => 'wrong'])->assertHasFormErrors(['your_password']);
    livewire(ListAdminTokens::class)->callAction(TestAction::make('edit')->table($token), ['name' => 'Mine', 'your_password' => 'wrong'])->assertHasFormErrors(['your_password']);
    livewire(ListAdminTokens::class)->callAction(TestAction::make('replace')->table($token), ['your_password' => ''])->assertHasFormErrors(['your_password']);

    expect(AdminToken::sole())->name->toBe('Ops')->token->id->toBe($id);
});

it('changes, replaces and revokes a token', function () {
    [$token, $old] = makeAdminToken(User::factory()->admin()->create(['name' => 'Grace']), ['203.0.113.4']);

    livewire(ListAdminTokens::class)
        ->assertSee('Grace')->assertSee('203.0.113.4')
        ->mountAction(TestAction::make('edit')->table($token))
        ->assertSchemaStateSet(['name' => 'Ops', 'allowed_ips' => '203.0.113.4'])
        ->setActionData(['name' => 'Ops agent', 'allowed_ips' => '', 'your_password' => 'password'])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertNotified('Token saved');
    expect($token->fresh())->name->toBe('Ops agent')->allowed_ips->toBe([])
        ->and(Activity::latest('id')->first()->detail())->toBe('Admin token · Was Ops · Any IP address');
    callMcp($old, path: '/mcp/admin')->assertOk();
    actingAs($this->admin);

    $page = livewire(ListAdminTokens::class)
        ->callAction(TestAction::make('replace')->table($token), ['lifetime' => 1, 'your_password' => 'password'])
        ->assertHasNoFormErrors()
        ->assertActionMounted('secret');
    callMcp($old, path: '/mcp/admin')->assertUnauthorized();
    callMcp($page->instance()->mountedActions[0]['data']['secret'], path: '/mcp/admin')->assertOk();
    expect($token->fresh()->user_id)->toBe($this->admin->id);
    actingAs($this->admin);

    livewire(ListAdminTokens::class)->callAction(TestAction::make('revoke')->table($token))->assertNotified('Ops agent revoked');
    expect(AdminToken::count())->toBe(0)->and(DB::table('personal_access_tokens')->count())->toBe(0);
});

it('warns that a change to an admin revokes their tokens', function (string $action) {
    makeAdminToken($grace = User::factory()->admin()->create());
    $other = User::factory()->admin()->create();

    livewire(ListUsers::class)->mountAction(TestAction::make($action)->table($grace))->assertMountedActionModalSee('Their admin tokens are revoked.');
    livewire(ListUsers::class)->mountAction(TestAction::make($action)->table($other))->assertMountedActionModalDontSee('Their admin tokens are revoked.');
})->with(['makeMember', 'resetTwoFactor', 'deactivate']);

it('warns only in the last two days before a token expires', function () {
    makeAdminToken($this->admin);

    travel(27)->days();
    livewire(ListAdminTokens::class)->assertSee('In 3 days');
    travel(2)->days();
    livewire(ListAdminTokens::class)->assertSee('Expires in 1 day');
});

it('never opens the token dialog from a link', function () {
    $context = ['action' => 'secret', 'actionArguments' => ['secret' => 'tarmac_admin_planted']];

    expect(Livewire::withQueryParams($context)->test(ListAdminTokens::class)->call('mountAction', 'secret', ['secret' => 'tarmac_admin_planted'])->get('mountedActions'))->toBe([]);
});

it('makes no token for an admin whose session ended meanwhile', function (Closure $change) {
    [$token] = makeAdminToken($this->admin);
    $signedIn = $this->admin->fresh();
    $change($this->admin->fresh());
    $other = User::factory()->admin()->create();
    [$othersToken] = makeAdminToken($other);

    expect(fn () => app(CreateAdminToken::class)->handle($signedIn, 'Ops', [], AdminTokenLifetime::Day))->toThrow(AuthorizationException::class)
        ->and(fn () => app(ReplaceAdminToken::class)->handle($signedIn, $othersToken, AdminTokenLifetime::Day))->toThrow(AuthorizationException::class)
        ->and(fn () => app(UpdateAdminToken::class)->handle($signedIn, $othersToken, 'Mine', []))->toThrow(AuthorizationException::class)
        ->and($othersToken->fresh()->name)->toBe($othersToken->name)
        ->and($othersToken->fresh()->user_id)->toBe($other->id)
        ->and(AdminToken::query()->whereBelongsTo($this->admin)->whereHas('token')->exists())->toBeFalse();
})->with([
    'deactivated' => fn (User $user) => app(DeactivateUser::class)->handle(User::factory()->admin()->create(), $user),
    'no longer an admin' => fn (User $user) => app(ChangeUserRole::class)->handle(User::factory()->admin()->create(), $user, Role::Member),
    'password changed' => fn (User $user) => app(UpdateProfile::class)->handle($user, $user->name, 'a-new-long-password'),
]);
