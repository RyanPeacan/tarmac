<?php

declare(strict_types=1);

use App\Actions\Apps\ConnectApp;
use App\Actions\Cards\AddComment;
use App\Actions\Users\DeactivateUser;
use App\Actions\Users\ReactivateUser;
use App\Actions\Users\RecoverUser;
use App\Actions\Users\ResetTwoFactor;
use App\Actions\Users\UpdateProfile;
use App\Enums\ActivityEvent;
use App\Filament\Resources\ConnectedApps\Pages\ListConnectedApps;
use App\Models\Activity;
use App\Models\Agent;
use App\Models\Card;
use App\Models\ConnectedApp;
use App\Models\Label;
use App\Models\Project;
use App\Models\User;
use Carbon\CarbonInterval;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Log;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Passport\Client;
use Laravel\Passport\Passport;
use Laravel\Passport\RefreshToken;
use Laravel\Passport\Token;
use Tests\Fixtures\ChangingServer;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\artisan;
use function Pest\Laravel\delete;
use function Pest\Laravel\freezeTime;
use function Pest\Laravel\get;
use function Pest\Laravel\getJson;
use function Pest\Laravel\post;
use function Pest\Laravel\travel;
use function Pest\Livewire\livewire;

beforeEach(function () {
    $this->user = User::factory()->create(['name' => 'Ada']);
});

function renewAccess(array $connection)
{
    return askForToken($connection['app']->client_id, ['grant_type' => 'refresh_token', 'refresh_token' => $connection['refresh']]);
}

describe('registration', function () {
    it('tells apps where to sign in', function () {
        callMcp(null)->assertUnauthorized()
            ->assertHeader('WWW-Authenticate', 'Bearer realm="mcp", resource_metadata="'.url('/.well-known/oauth-protected-resource/mcp').'"');
        getJson('/.well-known/oauth-protected-resource/mcp')->assertOk()->assertJsonPath('resource', url('/mcp'));
        getJson('/.well-known/oauth-authorization-server')->assertOk()
            ->assertJsonPath('registration_endpoint', url('/oauth/register'))
            ->assertJsonPath('grant_types_supported', ['authorization_code', 'refresh_token']);
    });

    it('accepts Claude, ChatGPT and this computer', function (string $address) {
        registerApp([$address])->assertCreated()->assertJsonMissingPath('client_secret');
    })->with([
        CLAUDE,
        'https://claude.com/api/mcp/auth_callback',
        'https://chatgpt.com/connector_platform_oauth_redirect',
        'https://chatgpt.com/connector/oauth/abc123',
        'http://localhost:52345/callback',
        'http://127.0.0.1:52345/callback',
    ]);

    it('refuses any other address', function (string $address) {
        registerApp([$address])->assertBadRequest()->assertJsonPath('error', 'invalid_redirect_uri');
        registerApp([CLAUDE, $address])->assertBadRequest();

        expect(Client::count())->toBe(0);
    })->with([
        'https://example.com/callback',
        'http://claude.ai/callback',
        'https://claude.ai.example.com/callback',
        'https://claude.ai@example.com/callback',
        'https://notclaude.ai/callback',
        'https://claude.ai:8443/callback',
        'http://localhost.example.com/callback',
        'http://localhost@example.com/callback',
        'cursor://callback',
        'javascript:alert(1)',
    ]);

    it('leaves invisible characters out of the name', function (string $name, string $kept) {
        $clientId = registerApp(name: $name)->assertCreated()->json('client_id');

        expect(Client::find($clientId)->name)->toBe($kept);
    })->with([
        ["Cla\u{202E}ude\u{200B}\n\nVerified", 'Claude Verified'],
        ["\u{200B}\u{202E}", 'MCP Client'],
    ]);

    it('is rate limited', function () {
        foreach (range(1, 10) as $ignored) {
            registerApp()->assertCreated();
        }

        registerApp()->assertTooManyRequests();
    });

    it('counts registrations apart from tokens and invites', function () {
        foreach (range(1, 30) as $ignored) {
            askForToken('unknown', ['grant_type' => 'refresh_token'])->assertUnauthorized();
        }

        registerApp()->assertCreated();
        expect(get('/invite/unknown')->getStatusCode())->not->toBe(429);
    });
});

describe('approval', function () {
    beforeEach(function () {
        $this->clientId = registerApp()->json('client_id');
    });

    it('sends people through sign-in first, and back afterwards', function () {
        get(approvalUrl($this->clientId))->assertRedirect('/login');

        expect(session('url.intended'))->toStartWith(url('/oauth/authorize?'))->toContain("client_id={$this->clientId}")->toContain('state=from-the-app');
        post('/oauth/authorize', ['auth_token' => 'x', 'access' => 'full'])->assertRedirect('/login');
    });

    it('is closed to people without two-factor login', function () {
        actingAs(User::factory()->admin()->withoutTwoFactor()->create());

        get(approvalUrl($this->clientId))->assertRedirect('/multi-factor-authentication/set-up');
        post('/oauth/authorize', ['auth_token' => 'x', 'access' => 'full'])->assertRedirect('/multi-factor-authentication/set-up');
    });

    it('is closed to deactivated people and ended sessions', function () {
        actingAs($this->user);
        get(approvalUrl($this->clientId))->assertOk();
        $token = session('authToken');

        app(DeactivateUser::class)->handle(User::factory()->admin()->create(), $this->user);
        auth()->forgetGuards();

        post('/oauth/authorize', ['auth_token' => $token, 'access' => 'full'])->assertRedirect('/login');
        expect(ConnectedApp::count())->toBe(0);
    });

    it('shows the app, the person and where it leads', function () {
        actingAs($this->user);

        $page = get(approvalUrl($this->clientId))->assertOk()
            ->assertSeeInOrder(['Connect Claude', '- ', 'Tarmac', '</title>'], false)
            ->assertSee('Connect an app')
            ->assertSee($this->user->email)
            ->assertSee('Sends you back to claude.ai')
            ->assertSee(CLAUDE)
            ->assertDontSee('admin rights')
            ->assertSee('value="read" class="fi-radio-input" checked', false)
            ->assertSeeInOrder(['<form id="approve" method="post"', 'form="approve"'], false);

        expect($page->headers->get('Content-Security-Policy'))->toContain("form-action 'self' https://claude.ai https://claude.com https://chatgpt.com;")
            ->and(get('/')->headers->get('Content-Security-Policy'))->toContain("form-action 'self';");
        actingAs(User::factory()->admin()->create());
        get(approvalUrl($this->clientId))->assertSee('It never gets your admin rights.');
    });

    it('warns about an app on this computer', function (string $address, string $source) {
        $clientId = registerApp([$address], 'Claude')->json('client_id');
        actingAs($this->user);

        $page = get(approvalUrl($clientId, ['redirect_uri' => $address]))->assertOk()
            ->assertSee('an app on this computer')
            ->assertSee('Only allow this if you just started');

        expect($page->headers->get('Content-Security-Policy'))->toContain("form-action 'self' {$source} https://claude.ai");
    })->with([
        ['http://localhost:52345/callback', 'http://localhost:52345'],
        ['http://127.0.0.1:52345/callback', 'http://127.0.0.1:52345'],
        // Browsers ignore an IPv6 address in the policy.
        ['http://[::1]:52345/callback', 'http:'],
    ]);

    it('never shows an app name as HTML', function () {
        $clientId = registerApp(name: '<img src=x>')->json('client_id');
        actingAs($this->user);

        get(approvalUrl($clientId))->assertOk()->assertDontSee('<img src=x>', false);
    });

    it('refuses an address the app did not register', function () {
        actingAs($this->user);

        get(approvalUrl($this->clientId, ['redirect_uri' => 'https://claude.ai/other']))->assertUnauthorized();
    });

    it('needs PKCE with S256', function (array $query) {
        actingAs($this->user);

        get(approvalUrl($this->clientId, $query))->assertBadRequest();
    })->with([
        'plain' => [['code_challenge_method' => 'plain']],
        'no method' => [['code_challenge_method' => '']],
        'no challenge' => [['code_challenge' => '']],
    ]);

    it('asks again when the app is already connected', function (string $prompt) {
        exchangeCode($this->clientId, approveApp($this->user, $this->clientId))->assertOk();

        get(approvalUrl($this->clientId, ['prompt' => $prompt]))->assertOk()->assertSee('Connect Claude');
    })->with(['', 'none', 'login']);

    it('asks again when the request itself says not to', function () {
        exchangeCode($this->clientId, approveApp($this->user, $this->clientId))->assertOk();

        $this->json('GET', approvalUrl($this->clientId), ['prompt' => 'none'])->assertOk()->assertSee('Connect Claude');
    });

    it('stops when the session ends while it waits', function (Closure $change) {
        $signedIn = $this->user->fresh();
        $change(User::factory()->admin()->create(), $this->user->fresh());

        expect(fn () => app(ConnectApp::class)->handle($signedIn, $this->clientId, CLAUDE, false))->toThrow(AuthorizationException::class)
            ->and(ConnectedApp::count())->toBe(0);
    })->with([
        'deactivated' => fn (User $admin, User $user) => app(DeactivateUser::class)->handle($admin, $user),
        'deactivated and back' => function (User $admin, User $user) {
            app(DeactivateUser::class)->handle($admin, $user);
            app(ReactivateUser::class)->handle($admin, $user);
        },
        'two-factor login reset' => fn (User $admin, User $user) => app(ResetTwoFactor::class)->handle($admin, $user),
        'password changed' => fn (User $admin, User $user) => app(UpdateProfile::class)->handle($user, $user->name, 'a-new-long-password'),
        'account recovered' => fn (User $admin, User $user) => app(RecoverUser::class)->handle($user, 'a-long-password'),
    ]);

    it('needs a choice, and a page that was shown', function () {
        actingAs($this->user);
        get(approvalUrl($this->clientId))->assertOk();

        post('/oauth/authorize', ['auth_token' => session('authToken')])->assertSessionHasErrors('access');
        post('/oauth/authorize', ['auth_token' => session('authToken'), 'access' => 'admin'])->assertSessionHasErrors('access');
        post('/oauth/authorize', ['auth_token' => 'wrong', 'access' => 'full'])->assertForbidden();

        expect(ConnectedApp::count())->toBe(0);
    });

    it('tells the app when it was refused', function () {
        actingAs($this->user);
        get(approvalUrl($this->clientId));

        $answer = delete('/oauth/authorize', ['auth_token' => session('authToken')])->assertRedirect();

        expect($answer->headers->get('Location'))->toStartWith(CLAUDE)->toContain('error=access_denied')->toContain('state=from-the-app')
            ->and(ConnectedApp::count())->toBe(0);
    });
});

describe('tokens', function () {
    it('lets the app in for an hour, and renews', function () {
        $clientId = registerApp()->json('client_id');
        $code = approveApp($this->user, $clientId);

        exchangeCode($clientId, $code, str_repeat('w', 64))->assertBadRequest();
        $first = exchangeCode($clientId, $code)->assertOk()->json();
        exchangeCode($clientId, $code)->assertBadRequest();
        expect($first['expires_in'])->toBeBetween(3590, 3600)
            ->and(RefreshToken::sole()->access_token_id)->toBe(Token::sole()->id);

        $renew = fn () => askForToken($clientId, ['grant_type' => 'refresh_token', 'refresh_token' => $first['refresh_token']]);
        $second = $renew()->assertOk()->json();
        callMcp($first['access_token'])->assertUnauthorized();
        callMcp($second['access_token'])->assertOk();
        $renew()->assertBadRequest();
    });

    it('refuses an expired token without reporting an error', function () {
        // The OAuth library reads the real clock, so the token has to start out expired.
        Passport::tokensExpireIn(CarbonInterval::hours(-1));
        $connection = connectApp($this->user);
        Log::spy();

        callMcp($connection['access'])->assertUnauthorized();
        callMcp('a.b.c')->assertUnauthorized();

        Log::shouldNotHaveReceived('error');
    });

    it('ends after 30 days without use', function () {
        freezeTime();
        $connection = connectApp($this->user);

        travel(29)->days();
        callMcp($connection['access'])->assertOk();
        travel(29)->days();
        callMcp($connection['access'])->assertOk();

        travel(30)->days();
        callMcp($connection['access'])->assertUnauthorized();
        actingAs($this->user);
        livewire(ListConnectedApps::class)->assertCanNotSeeTableRecords([$connection['app']]);
    });

    it('offers no other way to get a token', function (array $body) {
        $clientId = registerApp()->json('client_id');

        expect(askForToken($clientId, $body)->getStatusCode())->toBeIn([400, 401]);
        expect(Token::count())->toBe(0);
    })->with([
        'client credentials' => [['grant_type' => 'client_credentials', 'client_secret' => 'x']],
        'password' => [['grant_type' => 'password', 'username' => 'ada@example.com', 'password' => 'password']],
        'device' => [['grant_type' => 'urn:ietf:params:oauth:grant-type:device_code', 'device_code' => 'x']],
        'personal access' => [['grant_type' => 'personal_access']],
    ]);

    it('turns off the implicit flow', function () {
        $clientId = registerApp()->json('client_id');
        actingAs($this->user);

        get(approvalUrl($clientId, ['response_type' => 'token']))->assertBadRequest();
        post('/oauth/device/code')->assertNotFound();
    });

    it('slows down wrong tokens that look like an app', function () {
        foreach (range(1, 20) as $attempt) {
            callMcp("a.b.{$attempt}")->assertUnauthorized();
        }

        callMcp('a.b.c')->assertTooManyRequests();
    });
});

describe('access', function () {
    beforeEach(function () {
        Mcp::web('/changing', ChangingServer::class)->middleware('auth:mcp,connected-app');
    });

    it('sees exactly what its person sees', function () {
        $harbor = Project::factory()->create(['name' => 'Harbor']);
        Project::factory()->create(['name' => 'Secret']);
        $limited = connectApp(limitedTo($harbor), 'read');
        $everything = connectApp($this->user);

        expect(whoami($limited['access']))
            ->all_projects->toBeFalse()
            ->projects->toHaveCount(1)
            ->permissions->toBe(['read' => true, 'change' => false])
            ->and(whoami($everything['access']))
            ->person->toBe(['name' => 'Ada'])
            ->app->toBe(['name' => 'Claude'])
            ->must_name_agent->toBeFalse()
            ->all_projects->toBeTrue()
            ->projects->toHaveCount(2)
            ->not->toHaveKey('agents');
    });

    it('hides changes from a read-only app and refuses them', function () {
        $card = Card::factory()->create(['title' => 'Before']);
        $connection = connectApp($this->user, 'read');

        expect(callMcp($connection['access'], path: '/changing')->json('result.tools.*.name'))->toBe(['whoami'])
            ->and(renameCard($connection['access']))->toBe('Tool [rename_card] not found.')
            ->and($card->fresh()->title)->toBe('Before');
    });

    it('makes changes as the person, via the app', function () {
        $card = Card::factory()->create();
        $connection = connectApp($this->user);

        expect(callMcp($connection['access'], path: '/changing')->json('result.tools.1.inputSchema.properties'))->not->toHaveKey('agent')
            ->and(renameCard($connection['access'], ['agent' => 'Builder']))->toBe('You act as Ada, so leave out "agent".')
            ->and(renameCard($connection['access']))->toBe('Renamed by Ada')
            ->and(Activity::query()->where('event', ActivityEvent::CardEdited)->sole())
            ->actor_name->toBe('Ada')
            ->via->toBe('Claude');

        $comment = app(AddComment::class)->handle($this->user->fresh()->actingVia('Claude'), $card, 'Done');
        expect($comment->fresh()->via)->toBe('Claude');

        actingAs($this->user);
        get("/cards/{$card->key}")->assertOk()->assertSee('· via Claude');
        actingAs(User::factory()->admin()->create());
        get('/activity')->assertOk()->assertSee('Via Claude');
    });

    it('never has admin rights, but keeps the projects of an admin', function () {
        $admin = User::factory()->admin()->create();
        $admin->forceFill(['has_project_limits' => true])->save();
        $viaApp = User::findOrFail($admin->id)->actingVia('Claude');
        $trashed = Card::factory()->create(['deleted_at' => now()]);

        expect($admin->can('forceDelete', $trashed))->toBeTrue()
            ->and($viaApp->can('forceDelete', $trashed))->toBeFalse()
            ->and($viaApp->can('invite', User::class))->toBeFalse()
            ->and($viaApp->can('create', Label::class))->toBeTrue()
            ->and($viaApp->projectAccess()->isLimited())->toBeFalse();
    });

    it('limits calls for each app and token separately', function () {
        config(['tarmac.mcp_calls_per_minute' => 1]);
        $first = connectApp($this->user);
        $second = connectApp($this->user, name: 'ChatGPT');
        [$client, $token] = makeToken([Agent::factory()->create()]);
        // An app and a token with the same number are still counted apart.
        $second['app']->forceFill(['id' => $client->id + 1000])->save();
        $first['app']->forceFill(['id' => $client->id])->save();

        callMcp($first['access'])->assertOk();
        callMcp($first['access'])->assertTooManyRequests();
        callMcp($second['access'])->assertOk();
        callMcp($token)->assertOk();
    });

    it('never signs an app in to the website', function () {
        $connection = connectApp($this->user);
        auth()->logout();
        auth()->forgetGuards();

        get('/', ['Authorization' => "Bearer {$connection['access']}"])->assertRedirect('/login');
    });
});

describe('disconnecting', function () {
    it('lists only your own apps and disconnects them at once', function () {
        $connection = connectApp($this->user);
        $other = connectApp(User::factory()->create(), name: 'ChatGPT');
        callMcp($connection['access'])->assertOk();
        actingAs($this->user);

        get('/connected-apps')->assertOk()->assertSee('Connected apps')->assertSee('claude.ai');
        livewire(ListConnectedApps::class)
            ->assertCanSeeTableRecords([$connection['app']])
            ->assertCanNotSeeTableRecords([$other['app']])
            ->callTableAction('disconnect', $connection['app'])
            ->assertNotified('Claude disconnected');

        callMcp($connection['access'])->assertUnauthorized();
        renewAccess($connection)->assertBadRequest();
        callMcp($other['access'])->assertOk();
        expect(Activity::query()->latest('id')->first())
            ->event->toBe(ActivityEvent::AppDisconnected)
            ->detail()->toBe('Claude')
            ->and(Activity::query()->where('event', ActivityEvent::AppConnected)->first()->detail())->toBe('Claude · Full access');
    });

    it("keeps people away from someone else's app", function () {
        $app = connectApp($this->user)['app'];

        expect(User::factory()->admin()->create()->can('disconnect', $app))->toBeFalse()
            ->and($this->user->can('disconnect', $app))->toBeTrue();
    });

    it('stops apps with the person', function (Closure $change) {
        $connection = connectApp($this->user);
        callMcp($connection['access'])->assertOk();

        $change(User::factory()->admin()->create(), $this->user->fresh());

        callMcp($connection['access'])->assertUnauthorized();
        renewAccess($connection)->assertBadRequest();
        expect(ConnectedApp::count())->toBe(0);
    })->with([
        'deactivated' => fn (User $admin, User $user) => app(DeactivateUser::class)->handle($admin, $user),
        'deactivated and back' => function (User $admin, User $user) {
            app(DeactivateUser::class)->handle($admin, $user);
            app(ReactivateUser::class)->handle($admin, $user);
        },
        'two-factor login reset' => fn (User $admin, User $user) => app(ResetTwoFactor::class)->handle($admin, $user),
        'account recovered' => fn (User $admin, User $user) => app(RecoverUser::class)->handle($user, 'a-long-password'),
    ]);

    it('voids a code that was not used yet', function () {
        $clientId = registerApp()->json('client_id');
        $code = approveApp($this->user, $clientId);

        $this->user->disconnectApps();

        exchangeCode($clientId, $code)->assertBadRequest();
    });

    it('shows where the approved app leads, not the first address it registered', function () {
        $address = 'http://localhost:5000/callback';
        $clientId = registerApp([CLAUDE, $address])->json('client_id');
        actingAs($this->user);
        get(approvalUrl($clientId, ['redirect_uri' => $address]))->assertOk();
        post('/oauth/authorize', ['auth_token' => session('authToken'), 'access' => 'read'])->assertRedirect();

        livewire(ListConnectedApps::class)->assertTableColumnStateSet('destination', 'localhost', ConnectedApp::sole());
    });

    it('voids tokens issued during the disconnect when the app connects again', function () {
        $connection = connectApp($this->user);
        $clientId = $connection['app']->client_id;
        $connection['app']->delete();

        approveApp($this->user, $clientId);

        callMcp($connection['access'])->assertUnauthorized();
        renewAccess($connection)->assertBadRequest();
    });

    it('replaces the earlier connection when approved again', function () {
        $connection = connectApp($this->user);
        $clientId = $connection['app']->client_id;

        $tokens = exchangeCode($clientId, approveApp($this->user, $clientId, 'read'))->assertOk();

        callMcp($connection['access'])->assertUnauthorized();
        expect(whoami($tokens->json('access_token'))['permissions']['change'])->toBeFalse()
            ->and(ConnectedApp::count())->toBe(1);
    });
});

describe('clean-up', function () {
    it('removes apps nobody uses and old tokens each week', function () {
        $used = connectApp($this->user);
        registerApp(name: 'Never approved');
        travel(8)->days();
        renewAccess($used)->assertOk();
        registerApp(name: 'Just registered');

        artisan('tarmac:purge-apps')->assertSuccessful();

        expect(Client::pluck('name')->sort()->values()->all())->toBe(['Claude', 'Just registered'])
            ->and(ConnectedApp::count())->toBe(1)
            ->and(Token::count())->toBe(1)
            ->and(RefreshToken::count())->toBe(1);

        travel(31)->days();
        artisan('tarmac:purge-apps')->assertSuccessful();
        expect(Client::count())->toBe(0)->and(ConnectedApp::count())->toBe(0);

        $event = collect(app(Schedule::class)->events())->sole(fn ($event) => str_contains((string) $event->command, 'tarmac:purge-apps'));
        expect($event->expression)->toBe('0 0 * * 0');
    });
});
