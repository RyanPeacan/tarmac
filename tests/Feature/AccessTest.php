<?php

declare(strict_types=1);

use App\Enums\FileType;
use App\Mcp\Servers\AdminServer;
use App\Mcp\Servers\TarmacServer;
use App\Models\Agent;
use App\Models\Attachment;
use App\Models\Card;
use App\Models\Project;
use App\Models\User;
use App\Models\Webhook;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * Every route and every MCP tool, and who gets in. When one of these tests fails because
 * something isn't listed, decide who may use it, and add it to docs/security.md if it
 * opens a new way in.
 */

/** What each kind of door answers. Visitors that aren't named get '*'. */
const DOORS = [
    // Pages for anyone who is signed in with two-factor login.
    'people' => ['member' => 'in', 'without projects' => 'in', 'admin' => 'in', 'without two-factor' => 'to set-up', '*' => 'to sign-in'],
    'admins' => ['member' => 403, 'without projects' => 403, 'admin' => 'in', 'without two-factor' => 'to set-up', '*' => 'to sign-in'],
    // As "people", for a card or project that someone without projects can't see.
    'card' => ['member' => 'in', 'without projects' => 404, 'admin' => 'in', 'without two-factor' => 'to set-up', '*' => 'to sign-in'],
    // As "people", but refused without an approval page that was shown first.
    'approval' => ['member' => 403, 'without projects' => 403, 'admin' => 403, 'without two-factor' => 'to set-up', '*' => 'to sign-in'],
    // For anyone who is signed in, with two-factor login or not.
    'signed in' => ['member' => 'in', 'without projects' => 'in', 'admin' => 'in', 'without two-factor' => 'in', '*' => 'to sign-in'],
    '/mcp' => ['agent token' => 'in', 'read-only token' => 'in', 'chat app' => 'in', '*' => 401],
    '/mcp/admin' => ['admin token' => 'in', '*' => 401],
    'anyone' => ['*' => 'in'],
    // Needs a signature or a secret in the address, which none of the visitors has.
    'signature' => ['*' => 403],
    'livewire signature' => ['*' => 401],
    'secret' => ['*' => 404],
    'nobody' => ['*' => 404],
    // Filament's own, which fail because Tarmac has no exports or imports. They skip two-factor login.
    'unused' => ['member' => 'error 500', 'without projects' => 'error 500', 'admin' => 'error 500', 'without two-factor' => 'error 500', 'deactivated' => 'error 500', '*' => 401],
    'sign-out' => ['*' => 'to sign-in'],
    'no such method' => ['*' => 405],
];

const ROUTES = [
    'GET /' => 'people',
    'GET activity' => 'admins',
    'GET agents' => 'admins',
    'GET archive' => 'people',
    'GET attachments/{attachment}' => 'card',
    'GET cards/{cardKey}' => 'card',
    'PUT cards/{cardKey}/attachments' => 'card',
    'GET connected-apps' => 'people',
    'GET labels' => 'people',
    'GET lists' => 'admins',
    'GET profile' => 'people',
    'GET projects' => 'people',
    'GET projects/{project}/icon' => 'card',
    'PUT projects/{project}/icon' => 'card',
    'GET tokens' => 'admins',
    'GET tokens/admin' => 'admins',
    'GET trash' => 'admins',
    'GET users' => 'admins',
    'GET webhooks' => 'admins',
    'GET webhooks/{record}/deliveries' => 'admins',

    'GET login' => 'anyone',
    'POST logout' => 'sign-out',
    'GET multi-factor-authentication/set-up' => 'signed in',
    'GET password-reset/request' => 'anyone',
    'GET password-reset/reset' => 'signature',
    // The page says that the link doesn't work.
    'GET invite/{token}' => 'anyone',

    'POST mcp' => '/mcp',
    'GET mcp' => 'no such method',
    'DELETE mcp' => 'no such method',
    'POST mcp/admin' => '/mcp/admin',
    'GET mcp/admin' => 'no such method',
    'DELETE mcp/admin' => 'no such method',

    'GET oauth/authorize' => 'people',
    'POST oauth/authorize' => 'people',
    'DELETE oauth/authorize' => 'approval',
    'POST oauth/register' => 'anyone',
    'POST oauth/token' => 'anyone',
    'GET .well-known/oauth-authorization-server' => 'anyone',
    'GET .well-known/oauth-authorization-server/{path}' => 'anyone',
    'GET .well-known/oauth-authorization-server/mcp/admin' => 'nobody',
    'GET .well-known/oauth-protected-resource' => 'anyone',
    'GET .well-known/oauth-protected-resource/{path}' => 'anyone',
    'GET .well-known/oauth-protected-resource/mcp/admin' => 'nobody',

    'GET files/{secret}' => 'secret',
    'PUT files/{secret}' => 'secret',

    'GET up' => 'anyone',

    'GET filament/exports/{export}/download' => 'unused',
    'GET filament/imports/{import}/failed-rows/download' => 'unused',

    // Each component checks its own access again on every call.
    'POST livewire/update' => 'nobody',
    'GET livewire/livewire.js' => 'anyone',
    'GET livewire/livewire.min.js.map' => 'anyone',
    'GET livewire/livewire.csp.min.js.map' => 'anyone',
    'GET livewire/js/{component}.js' => 'nobody',
    'GET livewire/css/{component}.css' => 'nobody',
    'GET livewire/css/{component}.global.css' => 'nobody',
    'GET livewire/preview-file/{filename}' => 'livewire signature',
    'POST livewire/upload-file' => 'livewire signature',
];

/** The tools on /mcp, with who can use them. */
const TOOLS = [
    'whoami' => 'read',
    'get_board' => 'read',
    'list_cards' => 'read',
    'get_card' => 'read',
    'next_card' => 'read',
    'get_attachment' => 'read',
    'list_projects' => 'read',
    'create_card' => 'change',
    'update_card' => 'change',
    'move_card' => 'change',
    'archive_card' => 'change',
    'restore_card' => 'change',
    'delete_card' => 'change',
    'release_card' => 'change',
    'add_comment' => 'change',
    'update_comment' => 'change',
    'delete_comment' => 'change',
    'update_checklist' => 'change',
    'add_link' => 'change',
    'remove_link' => 'change',
    'update_pull_request' => 'change',
    'add_blocker' => 'change',
    'remove_blocker' => 'change',
    'start_upload' => 'change',
    'delete_attachment' => 'change',
    'update_project' => 'change',
    'start_project_icon_upload' => 'change',
    'claim_card' => 'change as an agent',
    'watch_card' => 'change as an agent',
    'unwatch_card' => 'change as an agent',
    'create_project' => 'change with every project',
    'sync_projects' => 'change with every project',
];

/**
 * @return array<string, string> Each name as in ROUTES, with the address as it is registered.
 */
function registeredRoutes(): array
{
    $routes = [];

    foreach (Route::getRoutes()->getRoutes() as $route) {
        foreach (array_diff($route->methods(), ['HEAD']) as $method) {
            $routes[$method.' '.preg_replace('/^livewire-\w+/', 'livewire', $route->uri())] = $route->uri();
        }
    }

    return $routes;
}

/**
 * @return list<string>
 */
function toolsOf(string $server): array
{
    $classes = (new ReflectionClass($server))->getDefaultProperties()['tools'];

    return array_map(fn (string $class): string => (new ReflectionClass($class))->newInstanceWithoutConstructor()->name(), $classes);
}

function outcome(TestResponse $response): string|int
{
    $target = parse_url((string) $response->headers->get('Location'), PHP_URL_PATH);

    return match (true) {
        $target === '/login' => 'to sign-in',
        $target === '/multi-factor-authentication/set-up' => 'to set-up',
        in_array($response->getStatusCode(), [401, 403, 404, 405], true) => $response->getStatusCode(),
        $response->getStatusCode() >= 500 => "error {$response->getStatusCode()}",
        default => 'in',
    };
}

beforeEach(function () {
    Storage::fake('local');
    config(['tarmac.admin_mcp' => true, 'app.debug' => false]);

    $this->builder = Agent::factory()->create(['name' => 'Builder']);
});

it('lists every route', function () {
    expect(array_keys(registeredRoutes()))->toEqualCanonicalizing(array_keys(ROUTES));
});

it('lists every tool', function () {
    expect(toolsOf(TarmacServer::class))->toEqualCanonicalizing(array_keys(TOOLS))
        ->and(toolsOf(AdminServer::class))->toEqualCanonicalizing(ADMIN_TOOLS);
});

it('lets each visitor in where they belong and nowhere else', function (string $visitor) {
    // The limits have tests of their own, and would get in the way of this many requests.
    $this->withoutMiddleware(ThrottleRequests::class);
    $member = User::factory()->create();
    $admin = User::factory()->admin()->create();
    $person = match ($visitor) {
        'member' => $member,
        'without projects' => limitedTo(),
        'admin' => $admin,
        'without two-factor' => User::factory()->admin()->withoutTwoFactor()->create(),
        'deactivated' => User::factory()->admin()->deactivated()->create(),
        default => null,
    };
    $secret = match ($visitor) {
        'agent token' => makeToken([$this->builder])[1],
        'read-only token' => makeToken([$this->builder], isReadOnly: true)[1],
        'admin token' => makeAdminToken($admin)[1],
        'chat app' => connectApp($admin)['access'],
        default => null,
    };
    $card = Card::factory()->for(Project::factory())->create();
    $attachment = new Attachment(['name' => 'notes.txt', 'type' => FileType::Text, 'size' => 5, 'path' => 'attachments/x']);
    $attachment->card()->associate($card);
    $attachment->uploader()->associate($member);
    $attachment->save();
    $card->project->forceFill(['icon_path' => 'attachments/x', 'icon_type' => FileType::Png, 'icon_size' => 5])->save();
    Storage::disk('local')->put('attachments/x', 'Notes');
    $values = [
        '{attachment}' => $attachment->id,
        '{cardKey}' => $card->key,
        '{project}' => $card->project_id,
        '{record}' => Webhook::factory()->create()->id,
        '{path}' => 'mcp',
        '{token}' => 'made-up', '{secret}' => 'made-up', '{export}' => 1, '{import}' => 1, '{component}' => 'made-up', '{filename}' => 'made-up',
    ];

    $outcomes = $expected = [];

    foreach (registeredRoutes() as $name => $uri) {
        $door = DOORS[ROUTES[$name] ?? 'nobody'];
        $expected[$name] = $door[$visitor] ?? $door['*'];

        app('auth')->forgetGuards();
        $this->flushSession();
        app('auth')->shouldUse('web');

        if ($person !== null) {
            $this->actingAs($person);
        }

        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => str_contains($name, 'mcp') ? 'application/json, text/event-stream' : 'text/html'];
        $outcomes[$name] = outcome($this->call(
            Str::before($name, ' '),
            '/'.ltrim(strtr($uri, $values), '/').($name === 'PUT cards/{cardKey}/attachments' ? '?name=notes.txt' : ''),
            server: $secret === null ? $server : [...$server, 'HTTP_AUTHORIZATION' => "Bearer {$secret}"],
            content: str_contains($name, 'mcp') ? '{"jsonrpc":"2.0","id":1,"method":"tools/list"}' : 'Notes',
        ));
    }

    expect($outcomes)->toBe($expected);
})->with([
    'nobody', 'member', 'without projects', 'admin', 'without two-factor', 'deactivated',
    'agent token', 'read-only token', 'admin token', 'chat app',
]);

it('gives each caller its own tools and refuses the rest', function (string $caller, array $allowed) {
    $admin = User::factory()->admin()->create();
    $project = Project::factory()->create();
    $secret = match ($caller) {
        'agent token' => makeToken([$this->builder])[1],
        'limited token' => makeToken([$this->builder], [$project])[1],
        'read-only token' => makeToken([$this->builder], isReadOnly: true)[1],
        'chat app' => connectApp($admin)['access'],
        'limited chat app' => connectApp(limitedTo($project))['access'],
        'read-only chat app' => connectApp($admin, 'read')['access'],
    };
    $tools = array_keys(array_filter(TOOLS, fn (string $access): bool => in_array($access, $allowed, true)));

    expect(callMcp($secret)->assertOk()->json('result.tools.*.name'))->toEqualCanonicalizing($tools);

    foreach ([...array_diff(array_keys(TOOLS), $tools), ...ADMIN_TOOLS] as $tool) {
        expect(callTool($secret, $tool)->json('error.message'))->toBe("Tool [{$tool}] not found.");
    }
})->with([
    ['agent token', ['read', 'change', 'change as an agent', 'change with every project']],
    ['limited token', ['read', 'change', 'change as an agent']],
    ['read-only token', ['read']],
    ['chat app', ['read', 'change', 'change with every project']],
    ['limited chat app', ['read', 'change']],
    ['read-only chat app', ['read']],
]);

it('gives an admin token the admin tools only', function () {
    [, $secret] = makeAdminToken();

    expect(callMcp($secret, path: '/mcp/admin')->json('result.tools.*.name'))->toEqualCanonicalizing(ADMIN_TOOLS);

    foreach (array_keys(TOOLS) as $tool) {
        expect(callAdminTool($secret, $tool)->json('error.message'))->toBe("Tool [{$tool}] not found.");
    }
});
