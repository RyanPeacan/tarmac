<?php

declare(strict_types=1);

use App\Actions\Tokens\CreateToken;
use App\Actions\Tokens\ReplaceToken;
use App\Actions\Tokens\RevokeToken;
use App\Actions\Tokens\UpdateToken;
use App\Enums\ActivityEvent;
use App\Enums\TokenLifetime;
use App\Filament\Resources\Tokens\Pages\ListTokens;
use App\Models\Activity;
use App\Models\Agent;
use App\Models\McpClient;
use App\Models\Project;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\freezeSecond;
use function Pest\Laravel\get;
use function Pest\Livewire\livewire;

beforeEach(function () {
    [$this->builder, $this->reviewer] = Agent::factory()->count(2)->sequence(['name' => 'Builder'], ['name' => 'Reviewer'])->create();
    actingAs($this->admin = User::factory()->admin()->create());
});

/**
 * @return array<string, mixed>
 */
function tokenForm(array $changes = []): array
{
    return [
        'name' => 'Builder CI',
        'agents' => Agent::query()->pluck('id')->all(),
        'project_scope' => 'all',
        'access' => 'full',
        'your_password' => 'password',
        ...$changes,
    ];
}

it('keeps members off the Tokens screen and away from its actions', function () {
    $member = User::factory()->create();
    [$client] = makeToken([$this->builder]);
    $changes = [
        fn () => app(CreateToken::class)->handle($member, 'Mine', [$this->builder->id], null, false, TokenLifetime::Year),
        fn () => app(UpdateToken::class)->handle($member, $client, 'Mine', [$this->builder->id], null, false),
        fn () => app(ReplaceToken::class)->handle($member, $client, TokenLifetime::Year),
        fn () => app(RevokeToken::class)->handle($member, $client),
    ];

    foreach ($changes as $change) {
        expect($change)->toThrow(AuthorizationException::class);
    }

    actingAs($member);
    get('/tokens')->assertForbidden();
    livewire(ListTokens::class)->assertForbidden();
});

it('creates a token that lasts a year and shows it once', function () {
    freezeSecond();
    $logged = '';
    Event::listen(function (MessageLogged $entry) use (&$logged): void {
        $logged .= $entry->message.json_encode($entry->context);
    });
    DB::listen(fn (QueryExecuted $query) => Log::debug($query->toRawSql()));
    $harbor = Project::factory()->create(['name' => 'Harbor']);

    $page = livewire(ListTokens::class)
        ->callAction('create', tokenForm(['project_scope' => 'selected', 'projects' => [$harbor->id], 'access' => 'read']))
        ->assertHasNoFormErrors()
        ->assertActionMounted('secret');
    $secret = $page->instance()->mountedActions[0]['data']['secret'];

    $client = McpClient::sole();
    expect($secret)->toStartWith('tarmac_agent_')
        ->and($client)->is_read_only->toBeTrue()->has_project_limits->toBeTrue()
        ->and($client->projectAccess()->allows($harbor->id))->toBeTrue()
        ->and($client->projectAccess()->allows(null))->toBeFalse()
        ->and($client->agents->pluck('name')->all())->toBe(['Builder', 'Reviewer'])
        ->and($client->token->expires_at->equalTo(now()->addDays(365)))->toBeTrue()
        ->and(Activity::sole())
        ->event->toBe(ActivityEvent::TokenCreated)
        ->subject_name->toBe('Builder CI')
        ->detail()->toBe('Builder, Reviewer · Harbor · Read-only');

    $stored = collect(Schema::getTableListing(Schema::getCurrentSchemaName(), schemaQualified: false))
        ->map(fn (string $table): string => DB::table($table)->get()->toJson())
        ->implode('');
    $secretPart = substr($secret, strlen('tarmac_agent_'), -8);
    expect($stored)->toContain('Builder CI')->not->toContain($secretPart);

    $page->call('unmountAction')->assertDontSee($secretPart);
    expect(json_encode($page->instance()->all()))->not->toContain($secretPart);
    callMcp($secret)->assertOk();
    expect($logged)->toContain('insert into')->not->toContain($secretPart);
    actingAs($this->admin);
    get('/tokens')->assertOk()->assertSee('tarmac_agent_…'.substr($secret, -4))->assertDontSee($secretPart);
    get('/activity')->assertOk()->assertDontSee($secretPart);
});

it('asks for the password before creating, changing or replacing a token', function () {
    [$client] = makeToken([$this->builder]);

    livewire(ListTokens::class)
        ->callAction('create', tokenForm(['your_password' => 'wrong']))
        ->assertHasFormErrors(['your_password']);
    livewire(ListTokens::class)
        ->callAction(TestAction::make('edit')->table($client), tokenForm(['name' => 'Changed', 'your_password' => 'wrong']))
        ->assertHasFormErrors(['your_password']);
    livewire(ListTokens::class)
        ->callAction(TestAction::make('replace')->table($client), ['your_password' => ''])
        ->assertHasFormErrors(['your_password']);

    expect(McpClient::sole())->name->toBe('Builder CI')->token->id->toBe($client->token->id);
});

it('never opens the token dialog from a link', function () {
    $context = ['action' => 'secret', 'actionArguments' => ['secret' => 'tarmac_agent_planted'], 'tableSearch' => ''];

    $page = Livewire::withQueryParams($context)->test(ListTokens::class)->call('mountAction', 'secret', ['secret' => 'tarmac_agent_planted']);
    expect($page->get('mountedActions'))->toBe([]);
});

it('says why there is nothing to choose or show', function () {
    makeToken([$this->builder]);

    $page = livewire(ListTokens::class)
        ->searchTable('nothing')->assertSee('No tokens match your search')
        ->searchTable('')->set('activeTab', 'expired')->assertSee('No expired tokens')
        ->mountAction('create')
        ->setActionData(['project_scope' => 'selected']);
    // Livewire sends an open form as a partial, which assertSee() doesn't look at.
    expect(json_encode($page->effects['partials']))->toContain('There are no projects yet.')->not->toContain('There are no agents yet.');

    McpClient::query()->delete();
    Agent::query()->delete();
    $page = livewire(ListTokens::class)->assertSee('No tokens yet')->mountAction('create');
    expect(json_encode($page->effects['partials']))->toContain('There are no agents yet.');
});

it('needs a name, an agent, and a project when limited', function () {
    livewire(ListTokens::class)
        ->callAction('create', tokenForm(['name' => '', 'agents' => [], 'project_scope' => 'selected', 'projects' => []]))
        ->assertHasFormErrors(['name', 'agents', 'projects']);

    expect(McpClient::count())->toBe(0);
});

it('changes what a token can do without changing the token', function () {
    $harbor = Project::factory()->create(['name' => 'Harbor']);
    [$client, $secret] = makeToken([$this->builder], [$harbor], isReadOnly: true);
    Activity::query()->delete();
    $edit = TestAction::make('edit')->table($client);

    livewire(ListTokens::class)
        ->mountAction($edit)
        ->assertSchemaStateSet(['name' => 'Builder CI', 'agents' => [$this->builder->id], 'project_scope' => 'selected', 'projects' => [$harbor->id], 'access' => 'read'])
        ->setActionData(['your_password' => 'password'])
        ->callMountedAction()
        ->assertHasNoFormErrors();
    expect(Activity::count())->toBe(0);

    livewire(ListTokens::class)
        ->callAction($edit, tokenForm(['name' => 'Everything']))
        ->assertHasNoFormErrors()
        ->assertNotified('Token saved');

    expect($client->fresh())->name->toBe('Everything')->is_read_only->toBeFalse()->has_project_limits->toBeFalse()
        ->agents->toHaveCount(2)
        ->and(Activity::sole())->event->toBe(ActivityEvent::TokenEdited)->detail()->toBe('Was Builder CI · Builder, Reviewer · All projects · Full access');
    callMcp($secret)->assertOk();
});

it('replaces a token, stopping the old one', function () {
    [$client, $old] = makeToken([$this->builder]);

    $page = livewire(ListTokens::class)
        ->callAction(TestAction::make('replace')->table($client), ['lifetime' => TokenLifetime::Month->value, 'your_password' => 'password'])
        ->assertHasNoFormErrors()
        ->assertActionMounted('secret');
    $new = $page->instance()->mountedActions[0]['data']['secret'];

    callMcp($old)->assertUnauthorized();
    callMcp($new)->assertOk();
    expect($client->tokens()->count())->toBe(1)
        ->and(Activity::query()->where('event', ActivityEvent::TokenReplaced)->count())->toBe(1);
});

it('revokes a token', function () {
    [$client, $secret] = makeToken([$this->builder]);

    livewire(ListTokens::class)
        ->callAction(TestAction::make('revoke')->table($client))
        ->assertNotified('Builder CI revoked')
        ->assertCanNotSeeTableRecords([$client]);

    callMcp($secret)->assertUnauthorized();
    expect(McpClient::count())->toBe(0)
        ->and(DB::table('personal_access_tokens')->count())->toBe(0)
        ->and(Activity::query()->where('event', ActivityEvent::TokenRevoked)->sole()->subject_name)->toBe('Builder CI');
});

it('shows last use and expiry, and sorts tokens into tabs', function () {
    [$used, $secret] = makeToken([$this->builder]);
    [$soon] = makeToken([$this->builder]);
    [$expired] = makeToken([$this->builder]);
    $soon->token->update(['expires_at' => now()->addDays(5)]);
    $expired->token->update(['expires_at' => now()->subDays(9)]);
    callMcp($secret)->assertOk();
    actingAs($this->admin);

    livewire(ListTokens::class)
        ->assertCanSeeTableRecords([$used, $soon, $expired])
        ->assertSee('127.0.0.1')
        ->assertSee('Expires in 5 days')
        ->assertSee('In 365 days')
        ->assertSee('Expired 1 week ago')
        ->assertTableColumnStateSet('last_used', 'Never', $soon)
        ->set('activeTab', 'active')
        ->assertCanSeeTableRecords([$used, $soon])->assertCanNotSeeTableRecords([$expired])
        ->set('activeTab', 'expired')
        ->assertCanSeeTableRecords([$expired])->assertCanNotSeeTableRecords([$used, $soon]);
});

it('shows nothing when every project of a limited token is gone', function () {
    [$client] = makeToken([$this->builder], [$project = Project::factory()->create()]);
    $project->delete();

    expect($client->fresh()->projectAccess())->isLimited()->toBeTrue()->allows($project->id)->toBeFalse()->allows(null)->toBeFalse();
});
