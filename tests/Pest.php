<?php

declare(strict_types=1);

use App\Actions\Tokens\CreateToken;
use App\Actions\Users\SetProjectLimits;
use App\Enums\TokenLifetime;
use App\Models\Agent;
use App\Models\BoardList;
use App\Models\McpClient;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
