<?php

declare(strict_types=1);

use App\Actions\AdminTokens\CreateAdminToken;
use App\Actions\Tokens\CreateToken;
use App\Actions\Users\SetProjectLimits;
use App\Enums\AdminTokenLifetime;
use App\Enums\TokenLifetime;
use App\Models\AdminToken;
use App\Models\Agent;
use App\Models\BoardList;
use App\Models\ConnectedApp;
use App\Models\McpClient;
use App\Models\Project;
use App\Models\User;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Webhooks\HostResolver;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Concurrency\MoveRandomCards;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(RefreshDatabase::class)->in('Feature');

pest()->extend(TestCase::class)->use(DatabaseTruncation::class)->afterEach(fn () => $this->truncateDatabaseTables())->in('Concurrency');

/**
 * @return list<int>
 */
function cardOrder(BoardList $list): array
{
    return $list->cards()->withTrashed()->ordered()->pluck('id')->all();
}

function tiedPositions(): int
{
    return MoveRandomCards::ties();
}

function limitedTo(Project ...$projects): User
{
    $user = User::factory()->create();
    app(SetProjectLimits::class)->handle(User::factory()->admin()->create(), $user, array_column($projects, 'id'));

    return $user->fresh();
}

/**
 * @param  list<Agent>  $agents
 * @param  list<Project>|null  $projects
 * @return array{McpClient, string} The token and its secret.
 */
function makeToken(array $agents, ?array $projects = null, bool $isReadOnly = false, TokenLifetime $lifetime = TokenLifetime::Year): array
{
    $secret = app(CreateToken::class)->handle(
        User::factory()->admin()->create(),
        'Builder CI',
        array_column($agents, 'id'),
        $projects === null ? null : array_column($projects, 'id'),
        $isReadOnly,
        $lifetime,
    );

    return [McpClient::query()->latest('id')->firstOrFail(), $secret];
}

/**
 * Asks /mcp the way a new request from outside would, with nobody remembered from the last one.
 *
 * @param  array<string, mixed>  $params
 * @param  array<string, string>  $headers
 */
function callMcp(?string $secret, string $method = 'tools/list', array $params = [], array $headers = [], string $path = '/mcp'): TestResponse
{
    app('auth')->forgetGuards();

    $response = test()->call(
        'POST',
        $path,
        server: test()->transformHeadersToServerVars([
            'Content-Type' => 'application/json',
            'Accept' => 'application/json, text/event-stream',
            ...($secret === null ? [] : ['Authorization' => "Bearer {$secret}"]),
            ...$headers,
        ]),
        content: (string) json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object) $params]),
    );

    app('auth')->forgetGuards();
    app('auth')->shouldUse('web');

    return $response;
}

const ADMIN_TOOLS = [
    'list_users', 'invite_member', 'cancel_invite', 'deactivate_member', 'reactivate_member',
    'list_lists', 'create_list', 'update_list', 'reorder_lists', 'delete_list',
    'list_webhooks', 'create_webhook', 'update_webhook', 'delete_webhook', 'send_test_webhook', 'list_deliveries',
];

const CLAUDE = 'https://claude.ai/api/mcp/auth_callback';

/**
 * @param  list<string>  $redirectUris
 */
function registerApp(array $redirectUris = [CLAUDE], string $name = 'Claude'): TestResponse
{
    return test()->postJson('/oauth/register', ['client_name' => $name, 'redirect_uris' => $redirectUris]);
}

/**
 * The address a chat app opens in the browser. The PKCE secret is always 64 times "v".
 *
 * @param  array<string, string>  $query
 */
function approvalUrl(string $clientId, array $query = []): string
{
    return '/oauth/authorize?'.http_build_query([
        'response_type' => 'code',
        'client_id' => $clientId,
        'redirect_uri' => CLAUDE,
        'scope' => 'mcp:use',
        'state' => 'from-the-app',
        'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', str_repeat('v', 64), true)), '+/', '-_'), '='),
        'code_challenge_method' => 'S256',
        ...$query,
    ]);
}

/**
 * Approves the app in a browser, and answers with the code the app gets.
 */
function approveApp(User $user, string $clientId, string $access = 'full'): string
{
    test()->actingAs($user)->get(approvalUrl($clientId))->assertOk();
    $answer = test()->post('/oauth/authorize', ['auth_token' => session('authToken'), 'access' => $access])->assertRedirect();
    parse_str((string) parse_url((string) $answer->headers->get('Location'), PHP_URL_QUERY), $query);

    return $query['code'];
}

/**
 * @param  array<string, string>  $body
 */
function askForToken(string $clientId, array $body): TestResponse
{
    return test()->postJson('/oauth/token', ['client_id' => $clientId, ...$body]);
}

function exchangeCode(string $clientId, string $code, string $verifier = ''): TestResponse
{
    return askForToken($clientId, [
        'grant_type' => 'authorization_code',
        'code' => $code,
        'redirect_uri' => CLAUDE,
        'code_verifier' => $verifier ?: str_repeat('v', 64),
    ]);
}

/**
 * @return array{app: ConnectedApp, access: string, refresh: string}
 */
function connectApp(User $user, string $access = 'full', string $name = 'Claude'): array
{
    $clientId = registerApp(name: $name)->json('client_id');
    $tokens = exchangeCode($clientId, approveApp($user, $clientId, $access))->assertOk();

    return [
        'app' => $user->connectedApps()->where('client_id', $clientId)->sole(),
        'access' => $tokens->json('access_token'),
        'refresh' => $tokens->json('refresh_token'),
    ];
}

/**
 * @param  array<string, mixed>  $arguments
 */
function callTool(string $secret, string $tool, array $arguments = []): TestResponse
{
    return callMcp($secret, 'tools/call', ['name' => $tool, 'arguments' => (object) $arguments]);
}

/**
 * @param  array<string, mixed>  $arguments
 * @return array<string, mixed>
 */
function toolAnswer(string $secret, string $tool, array $arguments = []): array
{
    return callTool($secret, $tool, $arguments)->assertOk()->assertJsonPath('result.isError', false)->json('result.structuredContent');
}

/**
 * @param  array<string, mixed>  $arguments
 */
function toolError(string $secret, string $tool, array $arguments = []): string
{
    return callTool($secret, $tool, $arguments)->assertOk()->assertJsonPath('result.isError', true)->json('result.content.0.text');
}

/**
 * @param  list<string>  $allowedIps
 * @return array{AdminToken, string} The token and its secret.
 */
function makeAdminToken(?User $admin = null, array $allowedIps = []): array
{
    $secret = app(CreateAdminToken::class)->handle($admin ?? User::factory()->admin()->create(), 'Ops', $allowedIps, AdminTokenLifetime::Month);

    return [AdminToken::query()->latest('id')->firstOrFail(), $secret];
}

/**
 * @param  array<string, mixed>  $arguments
 */
function callAdminTool(string $secret, string $tool, array $arguments = []): TestResponse
{
    return callMcp($secret, 'tools/call', ['name' => $tool, 'arguments' => (object) $arguments], path: '/mcp/admin');
}

/**
 * @param  array<string, mixed>  $arguments
 * @return array<string, mixed>
 */
function adminAnswer(string $secret, string $tool, array $arguments = []): array
{
    return callAdminTool($secret, $tool, $arguments)->assertOk()->assertJsonPath('result.isError', false)->json('result.structuredContent');
}

/**
 * @param  array<string, mixed>  $arguments
 */
function adminError(string $secret, string $tool, array $arguments = []): string
{
    return callAdminTool($secret, $tool, $arguments)->assertOk()->assertJsonPath('result.isError', true)->json('result.content.0.text');
}

/**
 * @return array<string, mixed>
 */
function whoami(string $secret): array
{
    return toolAnswer($secret, 'whoami');
}

function renameCard(string $secret, array $arguments = []): string
{
    $answer = callMcp($secret, 'tools/call', ['name' => 'rename_card', 'arguments' => (object) $arguments], path: '/changing');

    return $answer->json('result.content.0.text') ?? $answer->json('error.message');
}

/**
 * Makes every name point to these IP addresses, instead of asking a real DNS server.
 */
function resolveNamesTo(string ...$ips): void
{
    app()->instance(HostResolver::class, new class(array_values($ips)) extends HostResolver
    {
        public function __construct(private array $ips) {}

        public function addresses(string $host): array
        {
            return $this->ips;
        }
    });
}

/**
 * @param  list<Project>|null  $projects
 */
function webhookFor(BoardList $list, ?array $projects = null): Webhook
{
    $webhook = Webhook::factory()->create(['has_project_limits' => $projects !== null]);
    $webhook->lists()->attach($list);
    $webhook->limitedProjects()->attach(array_column($projects ?? [], 'id'));

    return $webhook;
}

function workQueue(): void
{
    Artisan::call('queue:work', ['--stop-when-empty' => true, '--sleep' => 0, '--memory' => 4096]);
}

/**
 * @return list<string>
 */
function landingReasons(): array
{
    return WebhookDelivery::orderBy('id')->get()
        ->map(fn (WebhookDelivery $delivery): string => json_decode($delivery->body)->data->reason)
        ->all();
}

function png(int $width = 10, int $height = 10): string
{
    return UploadedFile::fake()->image('x.png', $width, $height)->getContent();
}

/**
 * @return resource
 */
function streamOf(string $content)
{
    return Utils::streamFor($content)->detach();
}

function putFile(string $url, string $content = 'Notes'): TestResponse
{
    return test()->call('PUT', $url, content: $content);
}

function storedFiles(): array
{
    return Storage::disk('local')->allFiles();
}
