<?php

declare(strict_types=1);

use App\Access\ProjectAccess;
use App\Actions\Cards\AddBlocker;
use App\Actions\Cards\ArchiveCard;
use App\Actions\Cards\ClaimCard;
use App\Actions\Cards\CreateCard;
use App\Actions\Cards\MoveCard;
use App\Actions\Cards\ResumeCardWebhooks;
use App\Actions\Cards\SendCardsAgain;
use App\Actions\Webhooks\PauseWebhook;
use App\Actions\Webhooks\ResumeWebhook;
use App\Actions\Webhooks\SendDeliveryAgain;
use App\Actions\Webhooks\SendTest;
use App\Actions\Webhooks\UpdateWebhook;
use App\Enums\ActivityEvent;
use App\Enums\DeliveryStatus;
use App\Models\Activity;
use App\Models\Agent;
use App\Models\BoardList;
use App\Models\Card;
use App\Models\Project;
use App\Models\User;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config(['queue.default' => 'database']);
    resolveNamesTo('93.184.215.14');
    Http::preventStrayRequests();
    $this->freezeSecond();
    $this->admin = User::factory()->admin()->create(['name' => 'Sam']);
    $this->list = BoardList::factory()->create(['name' => 'Review', 'sends_landing_webhooks' => true, 'resend_minutes' => 15]);
    $this->quiet = BoardList::factory()->create();
});

function landCard(?Project $project = null): Card
{
    return app(CreateCard::class)->handle(test()->admin, test()->list, 'New', project: $project);
}

/**
 * The receivers answer in the meantime.
 */
function waitAndSendAgain(int $minutes): void
{
    WebhookDelivery::where('status', DeliveryStatus::Pending)->update(['status' => DeliveryStatus::Delivered]);
    test()->travel($minutes)->minutes();
    app(SendCardsAgain::class)->handle();
}

function builder(): Agent
{
    return Agent::factory()->create()->actingWith(ProjectAccess::everything());
}

it('sends a card again every few minutes, with a new id and what it is like now', function () {
    webhookFor($this->list);
    $card = landCard();

    waitAndSendAgain(14);
    expect(landingReasons())->toBe(['created']);

    waitAndSendAgain(1);
    waitAndSendAgain(14);
    expect(landingReasons())->toBe(['created', 'sent_again']);

    waitAndSendAgain(1);
    expect(landingReasons())->toBe(['created', 'sent_again', 'sent_again'])
        ->and(WebhookDelivery::distinct()->count('event_id'))->toBe(3)
        ->and(json_decode(WebhookDelivery::latest('id')->first()->body)->data)
        ->card->key->toBe($card->key)
        ->actor->toEqual((object) ['type' => 'server', 'name' => null]);

    $this->artisan('schedule:list')->expectsOutputToContain('send cards again');
});

it('sends a card again on time when the scheduler starts a little earlier', function () {
    webhookFor($this->list);
    $this->travelTo(now()->startOfMinute()->addSeconds(5));
    landCard();

    WebhookDelivery::query()->update(['status' => DeliveryStatus::Delivered]);
    $this->travelTo(now()->startOfMinute()->addMinutes(15));
    app(SendCardsAgain::class)->handle();

    expect(landingReasons())->toBe(['created', 'sent_again']);
});

it('does not pile up deliveries for a webhook that is still retrying', function () {
    [$down, $working] = [webhookFor($this->list), webhookFor($this->list)];
    $card = landCard();
    $working->deliveries()->update(['status' => DeliveryStatus::Delivered]);

    $this->travel(15)->minutes();
    app(SendCardsAgain::class)->handle();
    expect($down->deliveries()->count())->toBe(1)->and($working->deliveries()->count())->toBe(2);

    app(MoveCard::class)->handle($this->admin, $card, $this->quiet);
    app(MoveCard::class)->handle($this->admin, $card, $this->list);
    expect($down->deliveries()->count())->toBe(2);
});

it('stops sending a card again', function (Closure $change) {
    webhookFor($this->list);
    $card = landCard();

    $change->call($this, $card);
    waitAndSendAgain(20);

    expect(landingReasons())->toBe(['created']);
})->with([
    'when an agent claims it' => fn (Card $card) => app(ClaimCard::class)->handle(builder(), $card),
    'when it leaves the list' => fn (Card $card) => app(MoveCard::class)->handle($this->admin, $card, $this->quiet),
    'when it is archived' => fn (Card $card) => app(ArchiveCard::class)->handle($this->admin, $card),
    'while it is blocked' => fn (Card $card) => app(AddBlocker::class)->handle($this->admin, $card, Card::factory()->for($this->quiet, 'list')->create()),
    'when the minutes are cleared' => fn (Card $card) => $this->list->update(['resend_minutes' => null]),
    'when the switch is off' => fn (Card $card) => $this->list->update(['sends_landing_webhooks' => false]),
]);

it('sends a card again once its claim has run out', function () {
    webhookFor($this->list);
    app(ClaimCard::class)->handle(builder(), landCard());

    waitAndSendAgain(119);
    expect(landingReasons())->toBe(['created']);

    waitAndSendAgain(1);
    expect(landingReasons())->toBe(['created', 'sent_again']);
});

it('leaves cards alone that were in the list before its switch was on', function () {
    webhookFor($this->list);
    $this->list->update(['sends_landing_webhooks' => false]);
    landCard();
    $this->list->update(['sends_landing_webhooks' => true]);

    waitAndSendAgain(60);

    expect(WebhookDelivery::count())->toBe(0);
});

it('sends one delivery again by hand, to its own webhook, with a new id', function () {
    Http::fake();
    $webhook = webhookFor($this->list);
    webhookFor($this->list);
    $project = Project::factory()->create();
    $card = landCard($project);
    $first = $webhook->deliveries()->sole();

    $this->travel(1)->hours();
    app(SendDeliveryAgain::class)->handle($this->admin, $first);

    $again = WebhookDelivery::latest('id')->first();
    [$before, $after] = [json_decode($first->body, true), json_decode($again->body, true)];
    expect(WebhookDelivery::count())->toBe(3)
        ->and($again)->webhook_id->toBe($webhook->id)->card_id->toBe($card->id)->project_id->toBe($project->id)->event_id->not->toBe($first->event_id)
        ->and($after['id'])->toBe($again->event_id)
        ->and($after['timestamp'])->not->toBe($before['timestamp'])
        ->and($after['data'])->toBe([...$before['data'], 'reason' => 'sent_again']);

    workQueue();
    Http::assertSentCount(3);
});

it('pauses only the card that had too many deliveries, until an admin resumes it', function () {
    config(['tarmac.card_webhook_limit' => 3]);
    webhookFor($this->list);
    [$busy, $other] = [landCard(), landCard()];

    foreach (range(1, 4) as $round) {
        waitAndSendAgain(15);
        $round === 2 && app(ClaimCard::class)->handle(builder(), $other);
    }

    expect($busy->webhookDeliveries()->count())->toBe(3)
        ->and($busy->fresh()->webhooks_paused_at)->not->toBeNull();

    $member = User::factory()->create();
    expect(fn () => app(SendDeliveryAgain::class)->handle($this->admin, $busy->webhookDeliveries()->first()))->toThrow(AuthorizationException::class, 'paused')
        ->and(fn () => app(ResumeCardWebhooks::class)->handle($member, $busy))->toThrow(AuthorizationException::class);
    landCard();
    expect(WebhookDelivery::latest('id')->first()->card_id)->not->toBe($busy->id);

    app(ResumeCardWebhooks::class)->handle($this->admin, $busy);
    waitAndSendAgain(1);

    expect($busy->webhookDeliveries()->count())->toBe(4)
        ->and($busy->fresh()->webhooks_paused_at)->toBeNull()
        ->and($busy->activities()->pluck('event')->all())->toBe([ActivityEvent::CardCreated, ActivityEvent::CardWebhooksPaused, ActivityEvent::CardWebhooksResumed]);
});

it('counts the deliveries of the last 24 hours only', function () {
    config(['tarmac.card_webhook_limit' => 2]);
    $this->list->update(['resend_minutes' => 24 * 60]);
    webhookFor($this->list);
    $card = landCard();

    waitAndSendAgain(24 * 60);
    waitAndSendAgain(24 * 60);

    expect($card->webhookDeliveries()->count())->toBe(3)->and($card->fresh()->webhooks_paused_at)->toBeNull();
});

it('pauses a webhook after five failures in a row, and says why', function () {
    Http::fake(['*' => Http::response(status: 404)]);
    $webhook = webhookFor($this->list);

    foreach (range(1, 4) as $ignored) {
        landCard();
    }
    workQueue();
    expect($webhook->fresh())->failures->toBe(4)->isPaused()->toBeFalse();

    landCard();
    workQueue();
    landCard();

    expect($webhook->fresh())->isPaused()->toBeTrue()->pause_reason->toBe('5 deliveries in a row failed. The last one: 404 Not Found')
        ->and($webhook->deliveries()->count())->toBe(5)
        ->and(Activity::latest('id')->where('event', ActivityEvent::WebhookPaused)->sole())
        ->actor_name->toBeNull()
        ->detail()->toBe($webhook->fresh()->pause_reason);
});

it('starts counting failures again after a success or a new address', function (Closure $change) {
    $status = 404;
    Http::fake(function () use (&$status) {
        return Http::response(status: $status);
    });
    $webhook = webhookFor($this->list);
    foreach (range(1, 4) as $ignored) {
        landCard();
    }
    workQueue();

    $status = 200;
    $change->call($this, $webhook);
    workQueue();

    expect($webhook->fresh())->failures->toBe(0)->isPaused()->toBeFalse();
})->with([
    'a success' => fn (Webhook $webhook) => landCard(),
    'a new address' => fn (Webhook $webhook) => app(UpdateWebhook::class)->handle($this->admin, $webhook, 'New', 'https://other.example.com/', [], [], null),
]);

it('does not count what is not the fault of the receiver', function () {
    Http::fake(['*' => Http::response(status: 404)]);
    $webhook = webhookFor($this->list);
    foreach (range(1, 5) as $ignored) {
        landCard();
    }
    $webhook->update(['has_project_limits' => true]);
    foreach (range(1, 5) as $ignored) {
        app(SendTest::class)->handle($this->admin, $webhook);
    }
    workQueue();

    expect(WebhookDelivery::where('status', DeliveryStatus::Failed)->count())->toBe(10)
        ->and($webhook->fresh())->failures->toBe(0)->isPaused()->toBeFalse();
});

it('stops waiting deliveries when a webhook is paused, and skips cards until it is resumed', function () {
    Http::fake(['*' => Http::response(status: 503)]);
    $webhook = webhookFor($this->list);
    landCard();
    workQueue();

    app(PauseWebhook::class)->handle($this->admin, $webhook);
    landCard();
    $this->travel(5)->minutes();
    workQueue();

    Http::assertSentCount(1);
    expect(WebhookDelivery::sole())->status->toBe(DeliveryStatus::Failed)->error->toBe('The webhook was paused.')
        ->and(fn () => app(SendDeliveryAgain::class)->handle($this->admin, WebhookDelivery::sole()))->toThrow(AuthorizationException::class, 'Resume');

    app(ResumeWebhook::class)->handle($this->admin, $webhook);
    expect(WebhookDelivery::count())->toBe(1);

    waitAndSendAgain(10);
    expect(WebhookDelivery::count())->toBe(3)
        ->and(Activity::whereIn('event', [ActivityEvent::WebhookPaused, ActivityEvent::WebhookResumed])->pluck('actor_name')->all())->toBe(['Sam', 'Sam']);
});

it('sends a test once, also to a webhook that is paused and limited to projects', function (int $status, DeliveryStatus $result) {
    Http::fake(['*' => Http::response(status: $status)]);
    $webhook = webhookFor($this->list, []);
    app(PauseWebhook::class)->handle($this->admin, $webhook);

    app(SendTest::class)->handle($this->admin, $webhook);
    workQueue();
    $this->travel(1)->days();
    workQueue();

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request['type'] === 'webhook.test'
        && $request['data'] === ['webhook' => ['id' => $webhook->id, 'name' => $webhook->name], 'actor' => ['type' => 'person', 'name' => 'Sam']]
        && $request->hasHeader('webhook-signature') && $request->hasHeader('X-Tarmac-Signature'));
    expect(WebhookDelivery::sole())->status->toBe($result)->attempts->toBe(1)->response_status->toBe($status);
})->with([[200, DeliveryStatus::Delivered], [503, DeliveryStatus::Failed]]);

it('lets only admins pause, resume, test and send again', function () {
    $webhook = webhookFor($this->list);
    landCard();
    $member = User::factory()->create();

    foreach ([
        fn () => app(PauseWebhook::class)->handle($member, $webhook),
        fn () => app(ResumeWebhook::class)->handle($member, $webhook),
        fn () => app(SendTest::class)->handle($member, $webhook),
        fn () => app(SendDeliveryAgain::class)->handle($member, WebhookDelivery::sole()),
    ] as $change) {
        expect($change)->toThrow(AuthorizationException::class);
    }
});
