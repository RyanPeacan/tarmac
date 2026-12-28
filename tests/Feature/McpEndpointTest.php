<?php

declare(strict_types=1);

use App\Actions\Cards\AddComment;
use App\Actions\Tokens\ReplaceToken;
use App\Actions\Tokens\RevokeToken;
use App\Enums\ActivityEvent;
use App\Enums\TokenLifetime;
use App\Models\Activity;
use App\Models\Agent;
use App\Models\Card;
use App\Models\Project;
use App\Models\User;
use Laravel\Mcp\Facades\Mcp;
use Tests\Fixtures\ChangingServer;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\freezeTime;
use function Pest\Laravel\get;
use function Pest\Laravel\travel;

beforeEach(function () {
    [$this->builder, $this->reviewer, $this->tester] = Agent::factory()->count(3)
        ->sequence(['name' => 'Builder'], ['name' => 'Reviewer'], ['name' => 'Tester'])
        ->create();
});

/**
 * @return array<string, mixed>
 */
function whoami(string $secret): array
{
    return callMcp($secret, 'tools/call', ['name' => 'whoami', 'arguments' => (object) []])
        ->assertOk()
        ->assertJsonPath('result.isError', false)
        ->json('result.structuredContent');
}

function renameCard(string $secret, array $arguments = []): string
{
    $answer = callMcp($secret, 'tools/call', ['name' => 'rename_card', 'arguments' => (object) $arguments], path: '/changing');

    return $answer->json('result.content.0.text') ?? $answer->json('error.message');
}

it('lets a valid token in and introduces the server', function () {
    [$client, $secret] = makeToken([$this->builder]);

    callMcp($secret, 'initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'test', 'version' => '1']])
        ->assertOk()
        ->assertJsonPath('result.serverInfo.name', 'Tarmac')
        ->assertSee('Call whoami first');
    callMcp($secret)->assertOk()->assertJsonPath('result.tools.0.name', 'whoami')->assertJsonPath('result.tools.0.annotations.readOnlyHint', true);

    expect($client->token->last_used_at)->not->toBeNull()->and($client->token->last_used_ip)->toBe('127.0.0.1');
});

it('answers 401 without a valid token, whatever the client accepts', function (string $accept) {
    [$client, $secret] = makeToken([$this->builder], lifetime: TokenLifetime::Month);
    $headers = ['Accept' => $accept];
    $refused = fn (?string $secret) => callMcp($secret, headers: $headers)
        ->assertUnauthorized()
        ->assertHeader('WWW-Authenticate')
        ->assertExactJson(['message' => 'Unauthenticated.']);

    callMcp($secret, headers: $headers)->assertOk();
    $refused(null);
    $refused('tarmac_agent_wrong');
    $refused("{$client->token->id}|wrong");
    $refused($client->token->token);

    $new = app(ReplaceToken::class)->handle(User::factory()->admin()->create(), $client, TokenLifetime::Month);
    $refused($secret);
    callMcp($new, headers: $headers)->assertOk();

    travel(31)->days();
    $refused($new);

    [$other, $otherSecret] = makeToken([$this->builder]);
    callMcp($otherSecret, headers: $headers)->assertOk();
    app(RevokeToken::class)->handle(User::factory()->admin()->create(), $other);
    $refused($otherSecret);
})->with(['application/json, text/event-stream', 'text/html', '*/*']);

it('never accepts a browser session', function () {
    actingAs(User::factory()->admin()->create());
    get('/')->assertOk();

    test()->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertUnauthorized();
});

it('never signs a token in to the website', function () {
    [, $secret] = makeToken([$this->builder]);

    get('/', ['Authorization' => "Bearer {$secret}"])->assertRedirect('/login');
});

it('says how long to wait after too many calls, for that token only', function () {
    config(['tarmac.mcp_calls_per_minute' => 2]);
    freezeTime();
    [, $busy] = makeToken([$this->builder]);
    [, $quiet] = makeToken([$this->reviewer]);

    callMcp($busy)->assertOk();
    callMcp($busy)->assertOk();
    callMcp($busy)->assertTooManyRequests()
        ->assertHeader('Retry-After', '60')
        ->assertExactJson(['message' => 'Too many calls. Try again in 60 seconds.']);
    callMcp($quiet)->assertOk();

    travel(61)->seconds();
    callMcp($busy)->assertOk();
});

it('slows down repeated wrong tokens without locking out valid ones', function () {
    freezeTime();
    [, $secret] = makeToken([$this->builder]);

    foreach (range(1, 20) as $attempt) {
        callMcp("wrong-{$attempt}")->assertUnauthorized();
    }

    callMcp('wrong-21')->assertTooManyRequests()->assertHeader('Retry-After', '60');
    callMcp($secret)->assertOk();
    callMcp(null)->assertUnauthorized();
});

it('shows what the token can do', function () {
    [$harbor, $secret, $archived] = Project::factory()->count(3)
        ->sequence(['name' => 'Harbor', 'repo' => 'github.com/example/harbor'], ['name' => 'Secret'], ['name' => 'Old', 'archived_at' => now()])
        ->create();
    [, $limited] = makeToken([$this->reviewer, $this->builder], [$harbor, $archived], isReadOnly: true);
    [, $full] = makeToken([$this->builder]);

    expect(whoami($limited))
        ->token->name->toBe('Builder CI')
        ->agents->sequence(fn ($agent) => $agent->name->toBe('Builder'), fn ($agent) => $agent->name->toBe('Reviewer'))
        ->must_name_agent->toBeTrue()
        ->permissions->toBe(['read' => true, 'change' => false])
        ->all_projects->toBeFalse()
        ->projects->toBe([['id' => $harbor->id, 'name' => 'Harbor', 'repo' => 'github.com/example/harbor']])
        ->and(whoami($full))
        ->must_name_agent->toBeFalse()
        ->permissions->toBe(['read' => true, 'change' => true])
        ->all_projects->toBeTrue()
        ->projects->toHaveCount(2);
});

describe('changes', function () {
    beforeEach(function () {
        Mcp::web('/changing', ChangingServer::class)->middleware('auth:mcp');
        $this->card = Card::factory()->create(['title' => 'Before']);
    });

    it('makes a token for several agents name the one that acts', function () {
        [, $secret] = makeToken([$this->builder, $this->reviewer]);
        $refusal = 'Say which agent is acting, in "agent". This token speaks for: Builder, Reviewer.';

        expect(renameCard($secret))->toBe($refusal)
            ->and(renameCard($secret, ['agent' => ' ']))->toBe($refusal)
            ->and(renameCard($secret, ['agent' => 'Tester']))->toBe($refusal)
            ->and(renameCard($secret, ['agent' => 'Nobody']))->toBe($refusal)
            ->and($this->card->fresh()->title)->toBe('Before')
            ->and(renameCard($secret, ['agent' => ' reviewer']))->toBe('Renamed by Reviewer')
            ->and($this->card->fresh()->title)->toBe('Renamed');

        $schema = callMcp($secret, path: '/changing')->json('result.tools.1.inputSchema');
        expect($schema)->required->toBe(['agent'])->and($schema['properties']['agent']['enum'])->toBe(['Builder', 'Reviewer']);
    });

    it('needs no name when the token covers one agent, but refuses another', function () {
        [, $secret] = makeToken([$this->builder]);

        expect(renameCard($secret, ['agent' => 'Reviewer']))->toContain('This token speaks for: Builder.')
            ->and(renameCard($secret))->toBe('Renamed by Builder');
        expect(callMcp($secret, path: '/changing')->json('result.tools.1.inputSchema'))->not->toHaveKey('required');
    });

    it('hides changes from a read-only token and refuses them', function () {
        [$client, $secret] = makeToken([$this->builder], isReadOnly: true);

        expect(callMcp($secret, path: '/changing')->json('result.tools.*.name'))->toBe(['whoami'])
            ->and(renameCard($secret))->toBe('Tool [rename_card] not found.')
            ->and($this->card->fresh()->title)->toBe('Before');

        $client->update(['is_read_only' => false]);
        expect(renameCard($secret))->toBe('Renamed by Builder');
    });

    it("gives the agent its token's projects", function () {
        [, $secret] = makeToken([$this->builder], [Project::factory()->create()]);

        renameCard($secret);

        expect($this->card->fresh()->title)->toBe('Before');
    });

    it('records the token a change came through', function () {
        [$client, $secret] = makeToken([$this->builder]);
        renameCard($secret);

        expect(Activity::query()->where('event', ActivityEvent::CardEdited)->sole())
            ->actor_name->toBe('Builder')
            ->via->toBe('Builder CI');

        $agent = $this->builder->actingWith($client->projectAccess(), $client->name);
        $person = User::factory()->create();
        expect(app(AddComment::class)->handle($agent, $this->card, 'Done')->fresh()->via)->toBe('Builder CI')
            ->and(app(AddComment::class)->handle($person, $this->card, 'Thanks')->fresh()->via)->toBeNull();

        actingAs($person);
        get("/cards/{$this->card->key}")->assertOk()->assertSee('· via Builder CI');
        actingAs(User::factory()->admin()->create());
        get('/activity')->assertOk()->assertSee('Agent, via Builder CI');
    });
});
