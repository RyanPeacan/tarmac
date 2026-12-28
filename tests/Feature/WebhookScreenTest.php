<?php

declare(strict_types=1);

use App\Actions\Cards\CreateCard;
use App\Actions\Webhooks\PauseWebhook;
use App\Actions\Webhooks\SendTest;
use App\Enums\DeliveryStatus;
use App\Enums\Role;
use App\Filament\Pages\Board;
use App\Filament\Pages\ShowCard;
use App\Filament\Resources\BoardLists\Pages\ListBoardLists;
use App\Filament\Resources\Webhooks\Pages\ListDeliveries;
use App\Filament\Resources\Webhooks\Pages\ListWebhooks;
use App\Filament\Resources\Webhooks\WebhookResource;
use App\Models\Activity;
use App\Models\Agent;
use App\Models\BoardList;
use App\Models\Card;
use App\Models\Project;
use App\Models\User;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use Filament\Actions\Testing\TestAction;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Livewire\livewire;

beforeEach(function () {
    config(['queue.default' => 'database']);
    resolveNamesTo('93.184.215.14');
    $this->list = BoardList::factory()->create(['name' => 'Review', 'sends_landing_webhooks' => true]);
    actingAs($this->admin = User::factory()->admin()->create());
});

/**
 * @return array<string, mixed>
 */
function webhookForm(array $changes = []): array
{
    return [
        'name' => 'Wake Reviewer',
        'address' => 'https://agents.example.com/hooks/private-path',
        'lists' => [test()->list->id],
        'agents' => [],
        'project_scope' => 'all',
        ...$changes,
    ];
}

function shownSecret(Testable $page): string
{
    return $page->assertActionMounted('secret')->instance()->mountedActions[0]['data']['secret'];
}

it('keeps members away from webhooks and their deliveries', function () {
    $webhook = webhookFor($this->list);
    actingAs(User::factory()->create());

    get('/webhooks')->assertForbidden();
    get("/webhooks/{$webhook->id}/deliveries")->assertForbidden();
    livewire(ListWebhooks::class)->assertForbidden();
    livewire(ListDeliveries::class, ['record' => $webhook->id])->assertForbidden();
});

it('stops open screens when the admin is demoted', function () {
    $webhook = webhookFor($this->list);
    $pages = [livewire(ListWebhooks::class)->assertOk(), livewire(ListDeliveries::class, ['record' => $webhook->id])->assertOk()];
    $this->admin->forceFill(['role' => Role::Member])->save();

    foreach ($pages as $page) {
        $page->call('$refresh')->assertForbidden();
    }
});

it('creates a webhook and shows its secret once', function () {
    $logged = '';
    Event::listen(function (MessageLogged $entry) use (&$logged): void {
        $logged .= $entry->message.json_encode($entry->context);
    });
    $agent = Agent::factory()->create();
    $project = Project::factory()->create();

    $page = livewire(ListWebhooks::class)
        ->callAction('create', webhookForm(['agents' => [$agent->id], 'project_scope' => 'selected', 'projects' => [$project->id], 'your_password' => 'password']))
        ->assertHasNoFormErrors();
    $secret = shownSecret($page);

    $webhook = Webhook::sole();
    expect($webhook->secret)->toBe($secret)
        ->and($webhook->lists->modelKeys())->toBe([$this->list->id])
        ->and($webhook->agents->modelKeys())->toBe([$agent->id])
        ->and($webhook->limitedProjects->modelKeys())->toBe([$project->id]);

    $page->call('unmountAction');
    $stored = collect(Schema::getTableListing(Schema::getCurrentSchemaName(), schemaQualified: false))
        ->map(fn (string $table): string => DB::table($table)->get()->toJson())->implode('');

    foreach ([
        $page->html(),
        json_encode($page->instance()->all()),
        get('/webhooks')->assertOk()->assertSee('agents.example.com')->content(),
        get("/webhooks/{$webhook->id}/deliveries")->assertOk()->content(),
        get('/activity')->assertOk()->content(),
        $stored,
        $logged,
    ] as $visible) {
        expect($visible)->not->toContain($secret)->not->toContain('private-path');
    }
});

it('never opens the secret dialog from a link', function () {
    $page = Livewire::withQueryParams(['action' => 'secret', 'actionArguments' => ['secret' => 'whsec_planted']])
        ->test(ListWebhooks::class)
        ->call('mountAction', 'secret', ['secret' => 'whsec_planted']);

    expect($page->get('mountedActions'))->toBe([]);
});

it('asks for the password and makes a new secret only when the address changes', function () {
    $webhook = webhookFor($this->list);
    $secret = $webhook->secret;
    $edit = fn (array $changes) => livewire(ListWebhooks::class)->callAction(TestAction::make('edit')->table($webhook), webhookForm($changes));

    livewire(ListWebhooks::class)->callAction('create', webhookForm(['name' => 'Other']))->assertHasFormErrors(['your_password']);
    $edit(['address' => 'https://other.example.com/'])->assertHasFormErrors(['your_password']);
    $edit(['address' => 'https://other.example.com/', 'your_password' => 'wrong'])->assertHasFormErrors(['your_password']);
    expect(Webhook::sole())->address->toBe($webhook->address)->secret->toBe($secret);

    $edit(['name' => 'Renamed', 'address' => $webhook->address])->assertHasNoFormErrors()->assertNotified('Webhook saved')->assertActionNotMounted();
    expect($webhook->fresh())->name->toBe('Renamed')->secret->toBe($secret);

    $new = shownSecret($edit(['address' => 'https://other.example.com/', 'your_password' => 'password'])->assertHasNoFormErrors());
    expect($new)->not->toBe($secret)->toBe($webhook->fresh()->secret);
});

it('explains an address it refuses', function () {
    livewire(ListWebhooks::class)
        ->callAction('create', webhookForm(['address' => 'http://agents.example.com/', 'your_password' => 'password']))
        ->assertHasFormErrors(['address']);

    expect(Webhook::count())->toBe(0);
});

it('shows how a webhook is doing', function (array $webhook, ?array $delivery, string $status) {
    $record = webhookFor($this->list);
    $record->forceFill($webhook)->save();
    $delivery === null || $record->deliveries()->create(['event_id' => 'evt_1', 'event_type' => 'card.landed', 'body' => '{}', ...$delivery]);

    livewire(ListWebhooks::class)->assertTableColumnStateSet('status', $status, $record);
})->with([
    'never used' => [[], null, 'Not used yet'],
    'delivered' => [[], ['status' => DeliveryStatus::Delivered, 'attempts' => 1], 'Working'],
    'retrying' => [[], ['status' => DeliveryStatus::Pending, 'attempts' => 2], 'Retrying'],
    'failing' => [['failures' => 2], ['status' => DeliveryStatus::Failed, 'attempts' => 1], 'Failing'],
    'paused' => [['paused_at' => now()], null, 'Paused'],
    'a test that failed' => [[], ['event_type' => 'webhook.test', 'status' => DeliveryStatus::Failed, 'attempts' => 1], 'Failing'],
    'not tried yet' => [[], ['status' => DeliveryStatus::Pending, 'attempts' => 0], 'Waiting'],
]);

it('says why Tarmac paused a webhook, and counts those in the navigation', function () {
    [$failing, $byHand] = [webhookFor($this->list), webhookFor($this->list)];
    app(PauseWebhook::class)->handle($this->admin, $byHand);
    expect(WebhookResource::getNavigationBadge())->toBeNull();

    app(PauseWebhook::class)->handle(null, $failing, 'It kept failing.');

    get('/webhooks')->assertSee('It kept failing.')->assertSee('Paused because they kept failing');
    get("/webhooks/{$failing->id}/deliveries")->assertSee('It kept failing.');
});

it('still lists a webhook whose address can no longer be read', function () {
    $webhook = webhookFor($this->list);
    DB::table('webhooks')->update(['address' => 'from another key']);

    livewire(ListWebhooks::class)->assertSee('Unreadable')->callAction(TestAction::make('delete')->table($webhook));

    expect(Webhook::count())->toBe(0);
});

it('pauses, resumes and deletes a webhook', function () {
    $webhook = webhookFor($this->list);

    livewire(ListWebhooks::class)->callAction(TestAction::make('pause')->table($webhook))->assertActionHidden(TestAction::make('pause')->table($webhook));
    expect($webhook->fresh()->isPaused())->toBeTrue();

    livewire(ListDeliveries::class, ['record' => $webhook->id])->callAction('resume')->assertDispatched('refresh-topbar')->assertActionHidden('resume')->assertActionVisible('pause');
    expect($webhook->fresh()->isPaused())->toBeFalse();

    livewire(ListWebhooks::class)->callAction(TestAction::make('delete')->table($webhook));
    expect(Webhook::count())->toBe(0);
});

it('sends a test and shows the deliveries', function () {
    $webhook = webhookFor($this->list);

    livewire(ListWebhooks::class)
        ->callAction(TestAction::make('test')->table($webhook))
        ->assertRedirect("/webhooks/{$webhook->id}/deliveries");
    livewire(ListDeliveries::class, ['record' => $webhook->id])->callAction('test')->assertNoRedirect();

    expect(WebhookDelivery::where('event_type', 'webhook.test')->count())->toBe(2);
});

it('shows the deliveries of one webhook, and sends one again', function () {
    [$webhook, $other] = [webhookFor($this->list), webhookFor($this->list)];
    $card = app(CreateCard::class)->handle($this->admin, $this->list, '<b>Title</b>');
    app(SendTest::class)->handle($this->admin, $webhook);
    [$landed, $test] = $webhook->deliveries()->orderBy('id')->get();
    $landed->update(['status' => DeliveryStatus::Failed, 'attempts' => 7, 'response_status' => 502]);

    $page = livewire(ListDeliveries::class, ['record' => $webhook->id])
        ->assertCanSeeTableRecords([$landed, $test])
        ->assertCanNotSeeTableRecords($other->deliveries)
        ->assertSee(['502 Bad Gateway', '7 / 7', $card->key, 'webhook.test'])
        ->assertActionHidden(TestAction::make('sendAgain')->table($test))
        ->callAction(TestAction::make('sendAgain')->table($landed))
        ->assertNotified('Sent again, with a new id');
    expect($webhook->deliveries()->count())->toBe(3)->and($other->deliveries()->count())->toBe(1);

    app(PauseWebhook::class)->handle($this->admin, $webhook);
    livewire(ListDeliveries::class, ['record' => $webhook->id])->assertActionDisabled(TestAction::make('sendAgain')->table($landed));

    $page->mountAction(TestAction::make('body')->table($landed));
    expect(json_encode($page->effects, JSON_UNESCAPED_SLASHES))->toContain($landed->event_id);
});

it('sets when a list sends webhooks, and warns when none covers it', function () {
    $quiet = BoardList::factory()->create();
    $edit = TestAction::make('edit')->table($quiet);

    livewire(ListBoardLists::class)
        ->callAction($edit, ['sends_landing_webhooks' => true, 'resend_minutes' => 0])
        ->assertHasFormErrors(['resend_minutes']);
    livewire(ListBoardLists::class)
        ->callAction($edit, ['sends_landing_webhooks' => true, 'resend_minutes' => 15])
        ->assertHasNoFormErrors()
        ->assertSee(['every 15 min', 'No webhook covers it']);
    expect($quiet->fresh())->sends_landing_webhooks->toBeTrue()->resend_minutes->toBe(15);

    $warning = fn (): string => (string) json_encode(livewire(ListBoardLists::class)->mountAction($edit)->effects);
    expect($warning())->toContain('No working webhook covers this list');

    $webhook = webhookFor($quiet);
    webhookFor($this->list);
    livewire(ListBoardLists::class)->assertDontSee('No webhook covers it');
    expect($warning())->not->toContain('No working webhook covers this list');

    app(PauseWebhook::class)->handle($this->admin, $webhook);
    livewire(ListBoardLists::class)->assertSee('No webhook covers it');

    livewire(ListBoardLists::class)->callAction($edit, ['sends_landing_webhooks' => false])->assertHasNoFormErrors();
    expect($quiet->fresh())->sends_landing_webhooks->toBeFalse()->resend_minutes->toBeNull();
});

it('sets when a list sends comments, and warns when no webhook covers it', function () {
    $quiet = BoardList::factory()->create();
    $edit = TestAction::make('edit')->table($quiet);

    livewire(ListBoardLists::class)
        ->callAction($edit, ['sends_comment_webhooks' => true])
        ->assertHasNoFormErrors()
        ->assertSee(['Sends comments', 'No webhook covers it']);
    expect($quiet->fresh())->sends_comment_webhooks->toBeTrue()->sends_landing_webhooks->toBeFalse()
        ->and(json_encode(livewire(ListBoardLists::class)->mountAction($edit)->effects))->toContain('No working webhook covers this list');

    webhookFor($quiet);
    webhookFor($this->list);
    livewire(ListBoardLists::class)->assertDontSee('No webhook covers it');

    livewire(ListBoardLists::class)->callAction($edit, ['sends_comment_webhooks' => false])->assertHasNoFormErrors();
    expect($quiet->fresh()->sends_comment_webhooks)->toBeFalse();
});

it('includes card text only when an admin turns it on', function () {
    livewire(ListWebhooks::class)->callAction('create', [...webhookForm(), 'your_password' => 'password'])->assertHasNoFormErrors();
    $webhook = Webhook::sole();
    expect($webhook->includes_text)->toBeFalse();

    $edit = TestAction::make('edit')->table($webhook);
    livewire(ListWebhooks::class)->callAction($edit, ['includes_text' => true])->assertHasNoFormErrors();
    livewire(ListWebhooks::class)->assertSee('with card text');
    expect($webhook->fresh()->includes_text)->toBeTrue()
        ->and(Activity::latest('id')->first()->detail())->toContain('With card text');

    livewire(ListWebhooks::class)->callAction($edit, ['includes_text' => false])->assertHasNoFormErrors();
    expect($webhook->fresh()->includes_text)->toBeFalse();
});

it('creates a list that sends webhooks', function () {
    livewire(ListBoardLists::class)
        ->callAction('create', ['name' => 'To do', 'color' => 'blue', 'is_finished' => false, 'sends_landing_webhooks' => true, 'resend_minutes' => 30])
        ->assertHasNoFormErrors();

    expect(BoardList::where('name', 'To do')->sole())->sends_landing_webhooks->toBeTrue()->resend_minutes->toBe(30);
});

it('marks a card whose webhooks are paused, and lets only an admin resume them', function () {
    $card = Card::factory()->for($this->list, 'list')->create();
    $card->forceFill(['webhooks_paused_at' => now()])->save();
    $page = ['cardKey' => $card->key];

    actingAs(User::factory()->create());
    livewire(Board::class)->assertSee('Webhooks are paused');
    livewire(ShowCard::class, $page)->assertSee('An admin can resume them')->assertDontSee('Resume webhooks')->call('resumeWebhooks')->assertNotified('The webhooks were not resumed');
    expect($card->fresh()->webhooks_paused_at)->not->toBeNull();

    actingAs($this->admin);
    livewire(ShowCard::class, $page)->assertSee('Resume webhooks')->call('resumeWebhooks')->assertDontSee('Webhooks are paused for this card');
    expect($card->fresh()->webhooks_paused_at)->toBeNull();
    livewire(Board::class)->assertDontSee('Webhooks are paused');
});
