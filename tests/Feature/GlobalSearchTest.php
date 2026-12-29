<?php

declare(strict_types=1);

use App\Models\Agent;
use App\Models\Card;
use App\Models\Project;
use App\Models\User;
use App\Models\Webhook;
use Filament\Facades\Filament;
use Filament\GlobalSearch\GlobalSearchResult;
use Filament\Livewire\GlobalSearch;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Livewire\livewire;

/**
 * @return array<string, array<string, string>> The address of each result by its title, for each kind that has any.
 */
function found(string $search): array
{
    return Filament::getGlobalSearchProvider()->getResults($search)->getCategories()
        ->map(fn ($results): array => collect($results)
            ->mapWithKeys(fn (GlobalSearchResult $result): array => [implode(' ', [$result->title, ...$result->details]) => $result->url])
            ->all())
        ->filter()
        ->all();
}

beforeEach(function () {
    actingAs(User::factory()->admin()->create());
});

it('finds cards by part of their title or their whole key', function () {
    $card = Card::factory()->create(['title' => 'Paint the Zebra crossing']);
    Card::factory()->create(['title' => 'Something else']);
    $found = ['Cards' => ["{$card->key} · Paint the Zebra crossing" => url("/cards/{$card->key}")]];

    expect(found('zEBRA cross'))->toBe($found)
        ->and(found(strtolower($card->key)))->toBe($found)
        ->and(found('giraffe'))->toBe([]);

    livewire(GlobalSearch::class)
        ->set('search', ' zebra ')
        ->assertSee("{$card->key} · Paint the Zebra crossing")
        ->assertSeeHtml('href="'.url("/cards/{$card->key}").'"');
    get("/cards/{$card->key}")->assertOk();
});

it('marks archived cards and leaves out deleted ones', function () {
    $archived = Card::factory()->create(['title' => 'Zebra one', 'archived_at' => now()]);
    $hidden = Card::factory()->for(Project::factory()->create(['archived_at' => now()]))->create(['title' => 'Zebra two']);
    $deleted = Card::factory()->create(['title' => 'Zebra three']);
    $deleted->delete();

    expect(array_keys(found('zebra')['Cards']))->toBe(["{$hidden->key} · Zebra two Archived", "{$archived->key} · Zebra one Archived"])
        ->and(found($deleted->key))->toBe([]);
});

it('finds projects by name and repo', function () {
    $active = Project::factory()->create(['name' => 'Zebra shop', 'repo' => 'github.com/example/stripes']);
    Project::factory()->create(['name' => 'Old zebra & co', 'repo' => null, 'archived_at' => now()]);
    $activeUrl = url("/?project={$active->id}");
    $archivedUrl = url('/projects?search=Old%20zebra%20%26%20co');

    expect(found('zebra'))->toBe(['projects' => ['Zebra shop' => $activeUrl, 'Old zebra & co Archived' => $archivedUrl]])
        ->and(found('STRIPES'))->toBe(['projects' => ['Zebra shop' => $activeUrl]]);

    get($activeUrl)->assertOk()->assertSee('Project: Zebra shop');
    get($archivedUrl)->assertOk()->assertSee('Old zebra & co')->assertDontSee('Zebra shop');
});

it('finds agents and webhooks for admins', function () {
    Agent::factory()->create(['name' => 'Zebra bot']);
    Agent::factory()->create(['name' => 'Horse bot']);
    Webhook::factory()->create(['name' => 'Wake zebra']);
    Webhook::factory()->create(['name' => 'Wake horse']);
    $agentUrl = url('/agents?search=Zebra%20bot');
    $webhookUrl = url('/webhooks?search=Wake%20zebra');

    expect(found('zebra'))->toBe(['agents' => ['Zebra bot' => $agentUrl], 'webhooks' => ['Wake zebra' => $webhookUrl]]);

    get($agentUrl)->assertOk()->assertSee('Zebra bot')->assertDontSee('Horse bot');
    get($webhookUrl)->assertOk()->assertSee('Wake zebra')->assertDontSee('Wake horse');
});

it('gives members the search, without agents and webhooks', function () {
    Card::factory()->create(['title' => 'Zebra card']);
    Project::factory()->create(['name' => 'Zebra project']);
    Agent::factory()->create(['name' => 'Zebra agent']);
    Webhook::factory()->create(['name' => 'Zebra webhook']);

    expect(array_keys(found('zebra')))->toBe(['Cards', 'projects', 'agents', 'webhooks']);

    actingAs(User::factory()->create());
    get('/')->assertOk()->assertSeeLivewire(GlobalSearch::class);
    expect(array_keys(found('zebra')))->toBe(['Cards', 'projects']);
});

it('never finds what project limits hide', function () {
    $mine = Project::factory()->create(['name' => 'Zebra mine', 'repo' => 'github.com/zebra/mine']);
    $secret = Project::factory()->create(['name' => 'Zebra secret', 'repo' => 'github.com/zebra/hidden']);
    $archived = Project::factory()->create(['name' => 'Zebra old', 'archived_at' => now()]);
    $seen = Card::factory()->for($mine)->create(['title' => 'Zebra seen']);
    $hidden = [
        Card::factory()->for($secret)->create(['title' => 'Zebra unseen']),
        Card::factory()->for($secret)->create(['title' => 'Zebra unseen', 'archived_at' => now()]),
        Card::factory()->for($archived)->create(['title' => 'Zebra unseen']),
        Card::factory()->create(['title' => 'Zebra unseen', 'project_id' => null]),
    ];

    actingAs(limitedTo($mine));

    expect(array_map(array_keys(...), found('zebra')))->toBe(['Cards' => ["{$seen->key} · Zebra seen"], 'projects' => ['Zebra mine']])
        ->and(found('secret'))->toBe([])
        ->and(found('zebra/hidden'))->toBe([]);

    foreach ($hidden as $card) {
        expect(found($card->key))->toBe([]);
    }

    actingAs(limitedTo());
    expect(found('zebra'))->toBe([]);
});

it('shows at most 10 of each kind, with what is archived last', function () {
    $archivedCards = Card::factory()->count(6)->create(['title' => 'Zebra', 'archived_at' => now()]);
    $cards = Card::factory()->count(6)->create(['title' => 'Zebra']);
    Card::factory()->count(6)->create(['title' => 'Zebra', 'archived_at' => now()]);
    Project::factory()->create(['name' => 'A zebra', 'archived_at' => now()]);
    Project::factory()->count(11)->sequence(fn ($sequence): array => ['name' => "Zebra {$sequence->index}"])->create();
    Agent::factory()->count(11)->sequence(fn ($sequence): array => ['name' => "Zebra {$sequence->index}"])->create();
    Webhook::factory()->count(11)->sequence(fn ($sequence): array => ['name' => "Zebra {$sequence->index}"])->create();

    $found = found('zebra');

    expect(array_map(count(...), $found))->toBe(['Cards' => 10, 'projects' => 10, 'agents' => 10, 'webhooks' => 10])
        ->and(array_slice(array_values($found['Cards']), 0, 6))->toBe($cards->reverse()->map(fn (Card $card): string => url("/cards/{$card->key}"))->values()->all())
        ->and(array_keys($found['projects']))->not->toContain('A zebra Archived');

    $target = $archivedCards->first();
    Card::factory()->count(11)->create(['title' => "Follow up on {$target->key}"]);
    $byKey = array_keys(found($target->key)['Cards']);

    expect($byKey)->toHaveCount(10)
        ->and(last($byKey))->toBe("{$target->key} · Zebra Archived");
});

it('shows names and titles as text', function () {
    Card::factory()->create(['title' => 'Zebra <img src=x>']);
    Project::factory()->create(['name' => 'Zebra <b>shop</b>']);

    livewire(GlobalSearch::class)
        ->set('search', 'zebra')
        ->assertSee(['Zebra <img src=x>', 'Zebra <b>shop</b>'])
        ->assertDontSeeHtml(['<img src=x>', '<b>shop</b>']);
});
