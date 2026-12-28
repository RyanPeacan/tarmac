<?php

declare(strict_types=1);

use App\Actions\Agents\SaveAgent;
use App\Actions\Cards\ClaimCard;
use App\Actions\Cards\ReleaseCard;
use App\Enums\ActivityEvent;
use App\Enums\Color;
use App\Filament\Resources\Agents\Pages\ListAgents;
use App\Models\Activity;
use App\Models\Agent;
use App\Models\Card;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Auth\Access\AuthorizationException;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Livewire\livewire;

beforeEach(function () {
    actingAs($this->admin = User::factory()->admin()->create());
});

it('keeps members off the Agents screen and away from its actions', function () {
    $member = User::factory()->create();
    $agent = Agent::factory()->create();

    expect(fn () => app(SaveAgent::class)->handle($member, new Agent, 'Mine', Color::Red, null))->toThrow(AuthorizationException::class)
        ->and(fn () => app(SaveAgent::class)->handle($member, $agent, 'Mine', Color::Red, null))->toThrow(AuthorizationException::class);

    actingAs($member);
    get('/agents')->assertForbidden();
    livewire(ListAgents::class)->assertForbidden();
});

it('creates and edits an agent', function () {
    livewire(ListAgents::class)
        ->callAction('create', ['name' => 'Builder', 'color' => 'teal', 'description' => 'Writes code'])
        ->assertHasNoFormErrors()
        ->assertNotified('Agent created');
    $agent = Agent::sole();
    expect($agent)->name->toBe('Builder')->color->toBe(Color::Teal)->description->toBe('Writes code')
        ->and(Activity::sole()->event)->toBe(ActivityEvent::AgentCreated);

    $edit = TestAction::make('edit')->table($agent);
    livewire(ListAgents::class)
        ->mountAction($edit)
        ->assertSchemaStateSet(['name' => 'Builder', 'color' => Color::Teal, 'description' => 'Writes code'])
        ->callMountedAction()
        ->assertHasNoFormErrors();
    expect(Activity::count())->toBe(1);

    livewire(ListAgents::class)->callAction($edit, ['name' => ' Maker  Bot'])->assertHasNoFormErrors();
    expect($agent->fresh()->name)->toBe('Maker Bot')
        ->and(Activity::query()->where('event', ActivityEvent::AgentEdited)->sole()->detail())->toBe('Was Builder');
});

it('refuses a name another agent has', function (string $name) {
    Agent::factory()->create(['name' => 'Builder']);
    $other = Agent::factory()->create(['name' => 'Reviewer']);

    livewire(ListAgents::class)
        ->callAction('create', ['name' => $name, 'color' => 'teal'])
        ->assertHasFormErrors(['name' => 'An agent with this name already exists.']);
    livewire(ListAgents::class)
        ->callAction(TestAction::make('edit')->table($other), ['name' => $name])
        ->assertHasFormErrors(['name']);

    expect(Agent::pluck('name')->all())->toBe(['Builder', 'Reviewer']);
})->with(['Builder', 'builder ']);

it('shows active tokens and what an agent is doing', function () {
    $agent = Agent::factory()->create(['name' => 'Builder']);
    [$client] = makeToken([$agent]);
    $card = Card::factory()->create();
    $page = fn () => livewire(ListAgents::class);

    $page()->assertSee('Builder CI')->assertTableColumnStateSet('last_active', 'Never', $agent);

    $agent->actingWith($client->projectAccess());
    app(ClaimCard::class)->handle($agent, $card);
    $page()->assertTableColumnStateSet('last_active', 'Active now · 1 card', $agent);

    app(ReleaseCard::class)->handle($agent, $card);
    $this->travel(3)->days();
    $page()->assertTableColumnStateSet('last_active', '3 days ago', $agent);

    $client->token->update(['expires_at' => now()->subDay()]);
    $page()->assertDontSee('Builder CI')->assertSee('No active tokens');
});
