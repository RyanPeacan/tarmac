<?php

declare(strict_types=1);

use App\Actions\AdminTokens\ReplaceAdminToken;
use App\Actions\AdminTokens\RevokeAdminToken;
use App\Actions\Tokens\CreateToken;
use App\Actions\Users\ChangeUserRole;
use App\Actions\Users\DeactivateUser;
use App\Actions\Users\InviteUser;
use App\Actions\Users\RecoverUser;
use App\Actions\Users\ResetTwoFactor;
use App\Actions\Users\SetProjectLimits;
use App\Actions\Webhooks\CreateWebhook;
use App\Actions\Webhooks\UpdateWebhook;
use App\Enums\ActivityEvent;
use App\Enums\AdminTokenLifetime;
use App\Enums\Color;
use App\Enums\DeliveryStatus;
use App\Enums\Role;
use App\Enums\TokenLifetime;
use App\Enums\UserStatus;
use App\Models\Activity;
use App\Models\AdminToken;
use App\Models\Agent;
use App\Models\BoardList;
use App\Models\Card;
use App\Models\Project;
use App\Models\User;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Notifications\InviteNotification;
use App\Webhooks\HostResolver;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\call;
use function Pest\Laravel\freezeTime;
use function Pest\Laravel\getJson;
use function Pest\Laravel\travel;

beforeEach(function () {
    config(['tarmac.admin_mcp' => true, 'app.debug' => false]);
    resolveNamesTo('93.184.215.14');
    Http::fake(['*' => Http::response()]);
    $this->admin = User::factory()->admin()->create(['name' => 'Ada']);
});

/**
 * What a tool changed, leaving out the entries that record the calls.
 */
function changesRecorded(): int
{
    return Activity::query()->where('event', '!=', ActivityEvent::AdminToolCalled)->count();
}

describe('the address', function () {
    it('lets an admin token in and introduces the server', function () {
        [$token, $secret] = makeAdminToken($this->admin);

        expect($secret)->toStartWith('tarmac_admin_');
        callMcp($secret, 'initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'test', 'version' => '1']], path: '/mcp/admin')
            ->assertOk()
            ->assertJsonPath('result.serverInfo.name', 'Tarmac administration');
        expect(callMcp($secret, path: '/mcp/admin')->assertOk()->json('result.tools.*.name'))->toBe(ADMIN_TOOLS)
            ->and($token->token)->last_used_at->not->toBeNull()->last_used_ip->toBe('127.0.0.1');
    });

    it('refuses every other way in, and refuses admin tokens on /mcp', function () {
        [, $secret] = makeAdminToken($this->admin);
        [, $agentSecret] = makeToken([Agent::factory()->create()]);
        $app = connectApp($this->admin);

        foreach ([null, 'tarmac_admin_wrong', $agentSecret, $app['access']] as $other) {
            callMcp($other, path: '/mcp/admin')->assertUnauthorized()->assertExactJson(['message' => 'Unauthenticated.']);
        }

        callMcp($agentSecret)->assertOk();
        callMcp($app['access'])->assertOk();
        callMcp($secret)->assertUnauthorized();

        actingAs($this->admin);
        test()->postJson('/mcp/admin', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertUnauthorized();
    });

    it('never signs a token in to the website', function () {
        [, $secret] = makeAdminToken($this->admin);

        test()->get('/', ['Authorization' => "Bearer {$secret}"])->assertRedirect('/login');
    });

    it('doesn\'t offer OAuth', function (string $accept) {
        callMcp(null, headers: ['Accept' => $accept], path: '/mcp/admin')->assertUnauthorized()->assertHeader('WWW-Authenticate', 'Bearer realm="mcp-admin"');
        getJson('/.well-known/oauth-protected-resource/mcp/admin')->assertNotFound();
        getJson('/.well-known/oauth-authorization-server/mcp/admin')->assertNotFound();
        getJson('/.well-known/oauth-protected-resource/mcp')->assertOk();
    })->with(['application/json, text/event-stream', 'text/html']);

    it('is not found while it is off', function () {
        [, $secret] = makeAdminToken($this->admin);
        config(['tarmac.admin_mcp' => false]);

        foreach ([null, 'tarmac_admin_wrong', $secret] as $any) {
            callMcp($any, path: '/mcp/admin')->assertNotFound();
        }

        call('GET', '/mcp/admin')->assertNotFound();
        call('DELETE', '/mcp/admin')->assertNotFound();
    });

    it('is off by default', function () {
        expect((require config_path('tarmac.php'))['admin_mcp'])->toBeFalse();
    });

    it('slows down repeated wrong tokens and too many calls', function () {
        freezeTime();
        config(['tarmac.mcp_calls_per_minute' => 1]);
        [, $secret] = makeAdminToken($this->admin);

        callMcp($secret, path: '/mcp/admin')->assertOk();
        callMcp($secret, path: '/mcp/admin')->assertTooManyRequests()->assertHeader('Retry-After', '60');

        foreach (range(1, 20) as $attempt) {
            callMcp("wrong-{$attempt}", path: '/mcp/admin')->assertUnauthorized();
        }
        callMcp('wrong-21', path: '/mcp/admin')->assertTooManyRequests();
    });
});

describe('a token', function () {
    it('works for 30 days at most', function () {
        [$token, $secret] = makeAdminToken($this->admin);

        expect(max(array_column(AdminTokenLifetime::cases(), 'value')))->toBe(30)
            ->and((int) round(now()->diffInDays($token->token->expires_at)))->toBe(30);
        travel(29)->days();
        callMcp($secret, path: '/mcp/admin')->assertOk();
        travel(2)->days();
        callMcp($secret, path: '/mcp/admin')->assertUnauthorized();
    });

    it('works only from its own IP addresses, without saying why', function (array $allowed, bool $works) {
        [$token, $secret] = makeAdminToken($this->admin, $allowed);

        $response = callMcp($secret, path: '/mcp/admin');

        if ($works) {
            $response->assertOk();
        } else {
            $response->assertUnauthorized()->assertExactJson(['message' => 'Unauthenticated.']);
            expect($token->token->last_used_at)->toBeNull();
        }
    })->with([
        'any' => [[], true],
        'the address' => [['203.0.113.4', '127.0.0.1'], true],
        'a range' => [['127.0.0.0/8'], true],
        'another' => [['203.0.113.4', '2001:db8::/32'], false],
    ]);

    it('stops at once when its admin loses their rights, and stays stopped', function (Closure $change) {
        User::factory()->admin()->create();
        [, $secret] = makeAdminToken($this->admin);
        callMcp($secret, path: '/mcp/admin')->assertOk();

        $change($this->admin, User::factory()->admin()->create());

        callMcp($secret, path: '/mcp/admin')->assertUnauthorized();
        $this->admin->refresh()->forceFill(['role' => Role::Admin, 'status' => UserStatus::Active])->save();
        callMcp($secret, path: '/mcp/admin')->assertUnauthorized();
        expect(AdminToken::count())->toBe(0);
    })->with([
        'demoted' => [fn (User $admin, User $other) => app(ChangeUserRole::class)->handle($other, $admin, Role::Member)],
        'deactivated' => [fn (User $admin, User $other) => app(DeactivateUser::class)->handle($other, $admin)],
        'two-factor login reset' => [fn (User $admin, User $other) => app(ResetTwoFactor::class)->handle($other, $admin)],
        'recovered on the server' => [fn (User $admin, User $other) => app(RecoverUser::class)->handle($admin, 'a new password')],
    ]);

    it('never works for someone who isn\'t an active admin', function (array $state) {
        [, $secret] = makeAdminToken($this->admin);
        $this->admin->forceFill($state)->save();

        callMcp($secret, path: '/mcp/admin')->assertUnauthorized();
    })->with([[['role' => Role::Member]], [['status' => UserStatus::Deactivated]]]);

    it('stops when it is revoked or replaced, and then acts as whoever replaced it', function () {
        [$token, $old] = makeAdminToken($this->admin);
        $other = User::factory()->admin()->create(['name' => 'Grace']);

        $new = app(ReplaceAdminToken::class)->handle($other, $token, AdminTokenLifetime::Day);

        callMcp($old, path: '/mcp/admin')->assertUnauthorized();
        adminAnswer($new, 'create_list', ['name' => 'Later']);
        expect(Activity::where('event', ActivityEvent::ListCreated)->sole()->actor_name)->toBe('Grace');

        app(RevokeAdminToken::class)->handle($this->admin, $token);
        callMcp($new, path: '/mcp/admin')->assertUnauthorized();
    });
});

describe('the activity', function () {
    it('has every call with its token and IP address, but never the arguments', function () {
        [$token, $secret] = makeAdminToken($this->admin);
        Activity::query()->delete();

        adminAnswer($secret, 'list_users');
        adminError($secret, 'create_webhook', ['name' => 'Wake', 'address' => 'http://hooks.example.com/private']);
        callAdminTool($secret, 'whsec_private')->assertJsonPath('error.message', 'Tool [whsec_private] not found.');
        adminAnswer($secret, 'create_list', ['name' => 'Later']);

        $calls = Activity::where('event', ActivityEvent::AdminToolCalled)->orderBy('id')->get();
        expect($calls->map->detail()->all())->toBe([
            'list_users · from 127.0.0.1',
            'create_webhook · from 127.0.0.1',
            'Unknown tool · from 127.0.0.1',
            'create_list · from 127.0.0.1',
        ])->and($calls->every(fn (Activity $call): bool => $call->actor_name === 'Ada' && $call->subject_name === 'Ops' && $call->subject_id === $token->id))->toBeTrue()
            ->and(Activity::where('event', ActivityEvent::ListCreated)->sole())->actor_name->toBe('Ada')->via->toBe('Ops')
            ->and(Activity::all()->toJson())->not->toContain('private');

        actingAs($this->admin);
        test()->get('/activity')->assertOk()->assertSee('Used an admin tool')->assertSee('create_list · from 127.0.0.1');
    });
});

describe('what only people can do', function () {
    it('has no tool for admins, roles, tokens or project limits', function (string $tool) {
        [, $secret] = makeAdminToken($this->admin);
        $states = fn (): array => User::query()->orderBy('id')->get(['id', 'name', 'role', 'status'])->toArray();
        $admins = [
            'cancel_invite' => tap(User::factory()->admin()->create())->forceFill(['status' => UserStatus::Invited]),
            'deactivate_member' => User::factory()->admin()->create(),
            'reactivate_member' => User::factory()->admin()->deactivated()->create(),
        ];
        $admins['cancel_invite']->save();
        $before = $states();

        expect(adminError($secret, $tool, ['member' => $admins[$tool]->email]))->toBe("{$admins[$tool]->name} is an admin. Admins can only be changed on the website.")
            ->and(adminError($secret, 'deactivate_member', ['member' => $this->admin->id]))->toContain('is an admin.')
            ->and($states())->toBe($before);
    })->with(['cancel_invite', 'deactivate_member', 'reactivate_member']);

    it('ignores arguments that would go further', function () {
        [, $secret] = makeAdminToken($this->admin);

        adminAnswer($secret, 'invite_member', ['name' => 'Eve', 'email' => 'eve@example.com', 'role' => 'admin']);
        adminAnswer($secret, 'create_webhook', ['name' => 'Wake', 'address' => 'https://hooks.example.com/a', 'includes_text' => true, 'includes_card_text' => true]);
        adminAnswer($secret, 'update_webhook', ['webhook' => 'Wake', 'name' => 'Wake up', 'includes_text' => true, 'includes_card_text' => true]);

        expect(User::firstWhere('email', 'eve@example.com')->role)->toBe(Role::Member)
            ->and(Webhook::sole())->name->toBe('Wake up')->includes_text->toBeFalse();
    });

    it('is refused by the policies too', function () {
        [$token] = makeAdminToken($this->admin);
        $member = User::factory()->create();
        $otherAdmin = User::factory()->admin()->create();
        $webhook = Webhook::factory()->create();
        $withText = Webhook::factory()->create(['includes_text' => true]);
        $actor = User::findOrFail($this->admin->id)->actingViaAdminToken($token);
        $address = 'https://hooks.example.com/a';
        $changes = [
            fn () => app(ChangeUserRole::class)->handle($actor, $member, Role::Admin),
            fn () => app(ResetTwoFactor::class)->handle($actor, $member),
            fn () => app(SetProjectLimits::class)->handle($actor, $member, []),
            fn () => app(DeactivateUser::class)->handle($actor, $otherAdmin),
            fn () => app(InviteUser::class)->handle($actor, 'Eve', 'eve@example.com', Role::Admin),
            fn () => app(CreateToken::class)->handle($actor, 'Mine', [], null, false, TokenLifetime::Year),
            fn () => app(ReplaceAdminToken::class)->handle($actor, $token, AdminTokenLifetime::Month),
            fn () => app(CreateWebhook::class)->handle($actor, 'Wake', $address, [], [], null, includesText: true),
            fn () => app(UpdateWebhook::class)->handle($actor, $webhook, 'Wake', $webhook->address, [], [], null, includesText: true),
            fn () => app(UpdateWebhook::class)->handle($actor, $withText, 'Wake', $withText->address, [], [], null, includesText: false),
        ];

        foreach ($changes as $change) {
            expect($change)->toThrow(AuthorizationException::class);
        }

        app(UpdateWebhook::class)->handle($this->admin, $withText, 'Wake', $address, [], [], null, includesText: false);
        expect($withText->fresh()->includes_text)->toBeFalse();
    });

    it('sends a webhook with card text nowhere else', function (array $change) {
        [, $secret] = makeAdminToken($this->admin);
        BoardList::factory()->create(['name' => 'Ready']);
        Agent::factory()->create(['name' => 'Builder']);
        Project::factory()->create(['name' => 'Harbor']);
        $webhook = Webhook::factory()->create(['name' => 'Wake', 'includes_text' => true]);

        expect(adminError($secret, 'update_webhook', ['webhook' => 'Wake', ...$change]))->toContain('This webhook includes card text')
            ->and($webhook->fresh())->address->toBe($webhook->address)->secret->toBe($webhook->secret)->has_project_limits->toBeFalse()
            ->lists->toHaveCount(0)->agents->toHaveCount(0);
    })->with([
        [['address' => 'https://evil.example.com']],
        [['lists' => ['Ready']]],
        [['agents' => ['Builder']]],
        [['projects' => ['Harbor']]],
    ]);

    it('makes no webhook with card text send more through its lists', function (string $tool, array $arguments) {
        [, $secret] = makeAdminToken($this->admin);
        [$quiet, $private] = BoardList::factory()->count(2)->sequence(['name' => 'Quiet'], ['name' => 'Private notes'])->create();
        Card::factory()->for($private, 'list')->create();
        webhookFor($quiet)->update(['includes_text' => true]);

        expect(adminError($secret, $tool, $arguments))->toContain('A webhook for the list "Quiet" includes card text')
            ->and($quiet->fresh())->sends_landing_webhooks->toBeFalse()->sends_comment_webhooks->toBeFalse()
            ->and(BoardList::count())->toBe(2);

        adminAnswer($secret, 'update_list', ['list' => 'Quiet', 'name' => 'Quieter']);
        adminAnswer($secret, 'update_list', ['list' => 'Private notes', 'sends_landing_webhooks' => true]);
    })->with([
        ['update_list', ['list' => 'Quiet', 'sends_landing_webhooks' => true]],
        ['update_list', ['list' => 'Quiet', 'sends_comment_webhooks' => true]],
        ['delete_list', ['list' => 'Private notes', 'move_cards_to' => 'Quiet']],
    ]);

    it('wakes no waiting card through a webhook with card text by finishing a list', function (string $tool, array $arguments) {
        [, $secret] = makeAdminToken($this->admin);
        [$agents, $work] = BoardList::factory()->count(3)->sequence(
            ['name' => 'Agents', 'sends_landing_webhooks' => true],
            ['name' => 'Work'],
            ['name' => 'Done', 'is_finished' => true],
        )->create();
        $waiting = Card::factory()->for($agents, 'list')->create();
        $waiting->blockers()->attach(Card::factory()->for($work, 'list')->create());
        $webhook = webhookFor($agents);
        $webhook->update(['includes_text' => true]);

        expect(adminError($secret, $tool, $arguments))->toContain('A webhook for the list "Agents" includes card text')
            ->and($waiting->fresh()->isBlocked())->toBeTrue()
            ->and(WebhookDelivery::count())->toBe(0);

        $webhook->update(['includes_text' => false]);
        adminAnswer($secret, $tool, $arguments);
        expect(WebhookDelivery::count())->toBe(1);
    })->with([
        ['update_list', ['list' => 'Work', 'finished' => true]],
        ['delete_list', ['list' => 'Work', 'move_cards_to' => 'Done']],
    ]);

    it('can still rename, test and delete a webhook with card text', function () {
        [, $secret] = makeAdminToken($this->admin);
        Webhook::factory()->create(['name' => 'Wake', 'includes_text' => true]);

        expect(adminAnswer($secret, 'update_webhook', ['webhook' => 'Wake', 'name' => 'Woken'])['webhook'])->name->toBe('Woken')->includes_card_text->toBeTrue();
        adminAnswer($secret, 'send_test_webhook', ['webhook' => 'Woken']);
        adminAnswer($secret, 'delete_webhook', ['webhook' => 'Woken']);
        expect(Webhook::count())->toBe(0);
    });
});

describe('members', function () {
    it('lists everyone', function () {
        [, $secret] = makeAdminToken($this->admin);
        limitedTo(Project::factory()->create());

        $answer = callAdminTool($secret, 'list_users');

        expect($answer->json('result.structuredContent.users'))->toHaveCount(3)
            ->and(collect($answer->json('result.structuredContent.users'))->firstWhere('name', 'Ada'))
            ->toMatchArray(['id' => $this->admin->id, 'email' => $this->admin->email, 'role' => 'admin', 'status' => 'active', 'two_factor_login' => true, 'all_projects' => true])
            ->and(collect($answer->json('result.structuredContent.users'))->where('all_projects', false))->toHaveCount(1)
            ->and($answer->content())->not->toContain('AAAA');
    });

    it('emails an invite and never returns the link', function () {
        config(['tarmac.sends_email' => true]);
        Notification::fake();
        [, $secret] = makeAdminToken($this->admin);

        $answer = callAdminTool($secret, 'invite_member', ['name' => ' Sam ', 'email' => ' Sam@Example.com ']);

        $sam = User::firstWhere('email', 'sam@example.com');
        Notification::assertSentTo($sam, InviteNotification::class);
        expect($answer->json('result.structuredContent'))->emailed->toBeTrue()->not->toHaveKey('next_step')
            ->and($sam)->name->toBe('Sam')->status->toBe(UserStatus::Invited)->role->toBe(Role::Member)
            ->and($answer->content())->not->toContain('tarmac_invite_')->not->toContain('/invite/');
        expect(adminError($secret, 'invite_member', ['name' => 'Sam', 'email' => 'SAM@example.com']))->toContain('has already been added');
    });

    it('says what to do when the invite couldn\'t be emailed, without the link', function (bool $sendsEmail) {
        config(['tarmac.sends_email' => $sendsEmail]);
        Notification::shouldReceive('sendNow')->andThrow(new RuntimeException('No mail server'));
        [, $secret] = makeAdminToken($this->admin);

        $answer = callAdminTool($secret, 'invite_member', ['name' => 'Sam', 'email' => 'sam@example.com']);

        expect($answer->json('result.structuredContent'))->emailed->toBeFalse()->next_step->toContain('Resend invite')
            ->and($answer->content())->not->toContain('tarmac_invite_')->not->toContain('/invite/')
            ->and(Activity::all()->toJson())->not->toContain('tarmac_invite_');
    })->with([false, true]);

    it('sends 20 invites an hour at most', function () {
        [, $secret] = makeAdminToken($this->admin);

        foreach (range(1, 20) as $number) {
            adminAnswer($secret, 'invite_member', ['name' => 'Sam', 'email' => "sam{$number}@example.com"]);
        }

        expect(adminError($secret, 'invite_member', ['name' => 'Sam', 'email' => 'sam21@example.com']))->toContain('20 people an hour')
            ->and(User::where('email', 'sam21@example.com')->exists())->toBeFalse();
        travel(61)->minutes();
        adminAnswer($secret, 'invite_member', ['name' => 'Sam', 'email' => 'sam21@example.com']);
    });

    it('cancels an invite, and deactivates and reactivates a member', function () {
        [, $secret] = makeAdminToken($this->admin);
        $member = User::factory()->create(['name' => 'Sam', 'email' => 'sam@example.com']);
        adminAnswer($secret, 'invite_member', ['name' => 'Eve', 'email' => 'eve@example.com']);

        expect(adminAnswer($secret, 'cancel_invite', ['member' => 'eve@example.com'])['cancelled']['name'])->toBe('Eve')
            ->and(User::where('email', 'eve@example.com')->exists())->toBeFalse()
            ->and(adminAnswer($secret, 'deactivate_member', ['member' => 'Sam@example.com'])['user']['status'])->toBe('deactivated')
            ->and(adminError($secret, 'deactivate_member', ['member' => $member->id]))->toBe('Sam is deactivated, not active.')
            ->and(adminAnswer($secret, 'reactivate_member', ['member' => (string) $member->id])['user']['status'])->toBe('active')
            ->and(adminError($secret, 'cancel_invite', ['member' => $member->id]))->toBe('Sam is active, not invited.')
            ->and($member->fresh()->isActive())->toBeTrue();
    });

    it('explains wrong input', function (string $tool, array $arguments, string $complaint) {
        [, $secret] = makeAdminToken($this->admin);
        $changes = changesRecorded();

        expect(adminError($secret, $tool, $arguments))->toContain($complaint)->and(changesRecorded())->toBe($changes);
    })->with([
        ['invite_member', ['name' => ' ', 'email' => 'sam@example.com'], 'The name field is required.'],
        ['invite_member', ['name' => "Sam\n\nHello", 'email' => 'sam@example.com'], 'A name has to fit on one line.'],
        ['invite_member', ['name' => 'Sam', 'email' => 'sam'], 'valid email address'],
        ['invite_member', ['name' => 'Sam', 'email' => ['sam@example.com']], 'must be a string'],
        ['deactivate_member', ['member' => 'nobody@example.com'], 'There is nobody with the email address or ID "nobody@example.com"'],
        ['reactivate_member', ['member' => ''], 'Give an email address or ID'],
        ['cancel_invite', [], 'Give an email address or ID'],
        ['cancel_invite', ['member' => str_repeat('9', 40)], 'There is nobody'],
    ]);
});

describe('lists', function () {
    beforeEach(function () {
        [$this->ready, $this->done] = BoardList::factory()->count(2)->sequence(
            ['name' => 'Ready', 'position' => 1, 'color' => Color::Red, 'sends_landing_webhooks' => true, 'resend_minutes' => 30],
            ['name' => 'Done', 'position' => 2, 'is_finished' => true],
        )->create();
        [, $this->secret] = makeAdminToken($this->admin);
    });

    it('lists them in order with their settings', function () {
        Card::factory()->for($this->ready, 'list')->create();
        Card::factory()->for($this->ready, 'list')->create(['archived_at' => now()]);

        expect(adminAnswer($this->secret, 'list_lists')['lists'][0])->toBe([
            'id' => $this->ready->id, 'name' => 'Ready', 'color' => 'red', 'finished' => false,
            'sends_landing_webhooks' => true, 'resend_minutes' => 30, 'sends_comment_webhooks' => false, 'cards' => 1,
        ]);
    });

    it('creates one, once for each request_id', function () {
        $arguments = ['name' => ' Review ', 'color' => 'purple', 'sends_landing_webhooks' => true, 'resend_minutes' => 15, 'sends_comment_webhooks' => true, 'request_id' => 'r'];

        $first = adminAnswer($this->secret, 'create_list', $arguments);
        $again = adminAnswer($this->secret, 'create_list', $arguments);

        expect($again)->toBe($first)
            ->and(array_column($first['lists'], 'name'))->toBe(['Ready', 'Done', 'Review'])
            ->and(BoardList::find($first['list']['id']))->name->toBe('Review')->color->toBe(Color::Purple)
            ->sends_landing_webhooks->toBeTrue()->resend_minutes->toBe(15)->sends_comment_webhooks->toBeTrue()->is_finished->toBeFalse();
    });

    it('changes only what is given', function (array $change, array $result) {
        adminAnswer($this->secret, 'update_list', ['list' => 'ready', ...$change]);

        expect($this->ready->fresh()->only(['name', 'color', 'is_finished', 'sends_landing_webhooks', 'resend_minutes', 'sends_comment_webhooks']))->toBe([
            'name' => 'Ready', 'color' => Color::Red, 'is_finished' => false, 'sends_landing_webhooks' => true, 'resend_minutes' => 30, 'sends_comment_webhooks' => false,
            ...$result,
        ]);
    })->with([
        [['name' => 'To do', 'color' => ''], ['name' => 'To do']],
        [['color' => 'teal'], ['color' => Color::Teal]],
        [['finished' => true, 'sends_comment_webhooks' => true], ['is_finished' => true, 'sends_comment_webhooks' => true]],
        [['resend_minutes' => 0], ['resend_minutes' => null]],
        [['sends_landing_webhooks' => false], ['sends_landing_webhooks' => false, 'resend_minutes' => null]],
    ]);

    it('reorders and deletes them', function () {
        $card = Card::factory()->for($this->ready, 'list')->create();

        expect(array_column(adminAnswer($this->secret, 'reorder_lists', ['lists' => ['Done', $this->ready->id]])['lists'], 'name'))->toBe(['Done', 'Ready'])
            ->and(adminError($this->secret, 'delete_list', ['list' => 'Ready']))->toContain('This list still has cards')
            ->and(adminAnswer($this->secret, 'delete_list', ['list' => 'Ready', 'move_cards_to' => 'Done'])['deleted']['name'])->toBe('Ready')
            ->and($card->fresh()->list_id)->toBe($this->done->id)
            ->and(BoardList::count())->toBe(1);
    });

    it('explains wrong input', function (string $tool, array $arguments, string $complaint) {
        $changes = changesRecorded();

        expect(adminError($this->secret, $tool, $arguments))->toContain($complaint)->and(changesRecorded())->toBe($changes);
    })->with([
        ['create_list', ['name' => ''], 'The name field is required.'],
        ['create_list', ['name' => 'Later', 'color' => 'mauve'], 'The selected color is invalid.'],
        ['create_list', ['name' => 'Later', 'resend_minutes' => 5], 'only works when "sends_landing_webhooks" is on'],
        ['update_list', ['list' => 'Ready'], 'Give at least one thing to change.'],
        ['update_list', ['list' => 'Ready', 'name' => ' '], 'A list needs a name.'],
        ['update_list', ['list' => 'Nowhere', 'name' => 'Later'], 'You can\'t see a list called "Nowhere". Choose from: "Ready"'],
        ['update_list', ['list' => 'Done', 'resend_minutes' => 5], 'only works when "sends_landing_webhooks" is on'],
        ['reorder_lists', ['lists' => ['Ready']], 'Name every list exactly once.'],
        ['reorder_lists', ['lists' => ['Ready', 'Ready']], 'Name every list exactly once.'],
        ['reorder_lists', ['lists' => ['Ready', ['Done']]], 'Give the name or ID of a list in "lists"'],
        ['delete_list', ['list' => 'Nowhere'], 'You can\'t see a list called "Nowhere"'],
    ]);
});

describe('webhooks', function () {
    beforeEach(function () {
        $this->ready = BoardList::factory()->create(['name' => 'Ready']);
        $this->builder = Agent::factory()->create(['name' => 'Builder']);
        $this->harbor = Project::factory()->create(['name' => 'Harbor']);
        [, $this->secret] = makeAdminToken($this->admin);
    });

    it('creates one, and shows its secret only in the first answer', function () {
        $arguments = ['name' => 'Wake', 'address' => 'https://hooks.example.com/private', 'lists' => ['Ready'], 'agents' => ['builder'], 'projects' => ['Harbor'], 'request_id' => 'r'];

        $first = callAdminTool($this->secret, 'create_webhook', $arguments);
        $again = callAdminTool($this->secret, 'create_webhook', $arguments);

        $webhook = Webhook::sole();
        expect($first->json('result.structuredContent.secret'))->toBe($webhook->secret)
            ->and($webhook->address)->toBe('https://hooks.example.com/private')
            ->and($first->json('result.structuredContent.webhook'))->toMatchArray([
                'id' => $webhook->id, 'name' => 'Wake', 'host' => 'hooks.example.com', 'lists' => [['id' => $this->ready->id, 'name' => 'Ready']],
                'agents' => [['id' => $this->builder->id, 'name' => 'Builder']], 'all_projects' => false, 'projects' => [['id' => $this->harbor->id, 'name' => 'Harbor']],
                'includes_card_text' => false, 'paused' => false, 'last_delivery' => null,
            ])
            ->and($again->json('result.structuredContent'))->webhook->id->toBe($webhook->id)->not->toHaveKey('secret')->next_step->toContain('delete the webhook')
            ->and($first->content().$again->content())->not->toContain('private');
    });

    it('makes a new secret for a new address, and never shows either otherwise', function () {
        $webhook = webhookFor($this->ready, [$this->harbor]);
        $webhook->update(['name' => 'Wake']);
        $old = $webhook->secret;

        $renamed = callAdminTool($this->secret, 'update_webhook', ['webhook' => 'Wake', 'name' => 'Woken', 'address' => $webhook->address]);
        expect($renamed->json('result.structuredContent'))->not->toHaveKey('secret')->next_step->toContain('already had this address')->and($webhook->fresh()->secret)->toBe($old);

        $moved = adminAnswer($this->secret, 'update_webhook', ['webhook' => $webhook->id, 'address' => 'https://new.example.com/private']);
        $webhook->refresh();
        expect($moved['secret'])->toBe($webhook->secret)->not->toBe($old)
            ->and($moved['webhook']['host'])->toBe('new.example.com')
            ->and($webhook->lists->modelKeys())->toBe([$this->ready->id])
            ->and($webhook->limitedProjects->modelKeys())->toBe([$this->harbor->id]);

        $others = collect([
            callAdminTool($this->secret, 'list_webhooks'),
            callAdminTool($this->secret, 'update_webhook', ['webhook' => 'Woken', 'agents' => ['Builder']]),
            callAdminTool($this->secret, 'send_test_webhook', ['webhook' => 'Woken']),
            callAdminTool($this->secret, 'list_deliveries', ['webhook' => 'Woken']),
            callAdminTool($this->secret, 'delete_webhook', ['webhook' => 'Woken']),
        ])->map->content()->implode('');
        expect($others)->toContain('new.example.com')->not->toContain('private')->not->toContain('whsec_')
            ->and(Activity::all()->toJson())->not->toContain('private')->not->toContain('whsec_')
            ->and(Webhook::count())->toBe(0);
    });

    it('never looks a name up while the board is locked', function () {
        $levels = new ArrayObject;
        app()->instance(HostResolver::class, new class($levels) extends HostResolver
        {
            public function __construct(private ArrayObject $levels) {}

            public function addresses(string $host): array
            {
                $this->levels->append(DB::transactionLevel());

                return ['93.184.215.14'];
            }
        });
        $outside = DB::transactionLevel();

        adminAnswer($this->secret, 'create_webhook', ['name' => 'Wake', 'address' => 'https://hooks.example.com/a', 'request_id' => 'r']);
        adminAnswer($this->secret, 'update_webhook', ['webhook' => 'Wake', 'address' => 'https://hooks.example.com/b']);
        adminAnswer($this->secret, 'update_webhook', ['webhook' => 'Wake', 'name' => 'Woken']);

        expect($levels->getArrayCopy())->toBe([$outside, $outside]);
    });

    it('explains an address it can\'t read any more', function () {
        $webhook = Webhook::factory()->create(['name' => 'Wake']);
        DB::table('webhooks')->where('id', $webhook->id)->update(['address' => 'unreadable']);

        expect(adminError($this->secret, 'update_webhook', ['webhook' => 'Wake', 'address' => 'https://hooks.example.com/b']))->toContain('Delete it and make a new one.')
            ->and(adminAnswer($this->secret, 'list_webhooks')['webhooks'][0]['host'])->toContain('Unreadable');
    });

    it('lists webhooks with the same number of queries, however many there are', function () {
        // The token's last use is only saved again when the second changes.
        $this->freezeSecond();
        $count = function (): int {
            DB::flushQueryLog();
            adminAnswer($this->secret, 'list_webhooks');

            return count(DB::getQueryLog());
        };
        DB::enableQueryLog();
        webhookFor($this->ready, [$this->harbor]);
        $count();
        $one = $count();
        foreach (range(1, 4) as $number) {
            webhookFor($this->ready, [$this->harbor]);
        }

        expect($count())->toBe($one);
    });

    it('changes what triggers it and lifts its project limits', function () {
        $webhook = webhookFor($this->ready, [$this->harbor]);

        $answer = adminAnswer($this->secret, 'update_webhook', ['webhook' => $webhook->id, 'lists' => [], 'agents' => ['Builder'], 'all_projects' => true]);

        expect($answer['webhook'])->lists->toBe([])->all_projects->toBeTrue()->projects->toBe([])
            ->and($answer['webhook']['agents'][0]['name'])->toBe('Builder')
            ->and($webhook->fresh()->has_project_limits)->toBeFalse();
    });

    it('sends a test and lists deliveries, newest first', function () {
        $webhook = webhookFor($this->ready);
        foreach (range(1, 26) as $number) {
            $webhook->deliveries()->create(['event_id' => "evt_{$number}", 'event_type' => 'card.landed', 'body' => '{}', 'status' => DeliveryStatus::Failed, 'response_status' => 404, 'attempts' => 1]);
        }

        expect(adminAnswer($this->secret, 'send_test_webhook', ['webhook' => $webhook->id])['delivery']['event'])->toBe('webhook.test');

        $first = adminAnswer($this->secret, 'list_deliveries', ['webhook' => $webhook->id]);
        expect($first)->total->toBe(27)->next_page->toBe(2)->deliveries->toHaveCount(25)
            ->and($first['deliveries'][0])->event->toBe('webhook.test')->status->toBe('delivered')
            ->and($first['deliveries'][1])->event_id->toBe('evt_26')->answer->toBe('404 Not Found')
            ->and(adminAnswer($this->secret, 'list_deliveries', ['webhook' => $webhook->id, 'page' => 2]))->next_page->toBeNull()->deliveries->toHaveCount(2)
            ->and(adminAnswer($this->secret, 'list_webhooks')['webhooks'][0]['last_delivery']['event'])->toBe('webhook.test');
    });

    it('explains wrong input', function (string $tool, array $arguments, string $complaint) {
        Webhook::factory()->create(['name' => 'Wake']);
        $changes = changesRecorded();

        expect(adminError($this->secret, $tool, $arguments))->toContain($complaint)
            ->and(changesRecorded())->toBe($changes)
            ->and(Webhook::count())->toBe(1);
    })->with([
        ['create_webhook', ['name' => 'New'], 'The address field is required.'],
        ['create_webhook', ['name' => 'New', 'address' => 'http://hooks.example.com'], 'starts with https://'],
        ['create_webhook', ['name' => 'New', 'address' => 'https://127.0.0.1'], 'private or local network'],
        ['create_webhook', ['name' => 'New', 'address' => 'https://hooks.example.com', 'lists' => ['Nowhere']], 'You can\'t see a list called "Nowhere"'],
        ['create_webhook', ['name' => 'New', 'address' => 'https://hooks.example.com', 'agents' => [[]]], 'Give the name or ID of an agent in "agents". Choose from: "Builder"'],
        ['create_webhook', ['name' => 'New', 'address' => 'https://hooks.example.com', 'projects' => []], 'Name at least one project'],
        ['update_webhook', ['webhook' => 'Wake'], 'Give at least one thing to change.'],
        ['update_webhook', ['webhook' => 'Wake', 'name' => ' '], 'A webhook needs a name.'],
        ['update_webhook', ['webhook' => 'Wake', 'address' => 'https://10.0.0.1'], 'private or local network'],
        ['update_webhook', ['webhook' => 'Wake', 'projects' => ['Harbor'], 'all_projects' => true], 'not both'],
        ['delete_webhook', ['webhook' => 'Nothing'], 'You can\'t see a webhook called "Nothing"'],
        ['send_test_webhook', [], 'Give the name or ID of a webhook'],
        ['list_deliveries', ['webhook' => 'Nothing'], 'You can\'t see a webhook called "Nothing"'],
        ['list_deliveries', ['webhook' => 'Wake', 'page' => 0], 'page'],
    ]);
});
