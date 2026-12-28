<?php

declare(strict_types=1);

use App\Access\ProjectAccess;
use App\Actions\Cards\AddBlocker;
use App\Actions\Cards\ArchiveCard;
use App\Actions\Cards\CreateCard;
use App\Actions\Cards\MoveCard;
use App\Actions\Cards\RemoveBlocker;
use App\Actions\Cards\RestoreCard;
use App\Actions\Cards\UpdateCard;
use App\Actions\Lists\CreateList;
use App\Actions\Lists\DeleteList;
use App\Actions\Lists\UpdateList;
use App\Actions\Projects\ArchiveProject;
use App\Actions\Projects\RestoreProject;
use App\Actions\Webhooks\DeleteWebhook;
use App\Actions\Webhooks\QueueOverdueDeliveries;
use App\Enums\CardPlace;
use App\Enums\Color;
use App\Enums\DeliveryStatus;
use App\Jobs\SendWebhook;
use App\Models\Agent;
use App\Models\BoardList;
use App\Models\Card;
use App\Models\Project;
use App\Models\User;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Webhooks\SignatureHeaders;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as PsrRequest;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config(['queue.default' => 'database']);
    resolveNamesTo('93.184.215.14');
    Http::preventStrayRequests();
    $this->user = User::factory()->admin()->create(['name' => 'Sam']);
    $this->list = BoardList::factory()->create(['name' => 'Review', 'sends_landing_webhooks' => true]);
    $this->quiet = BoardList::factory()->create();
    $this->done = BoardList::factory()->finished()->create();
});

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

it('sends a card that is created in, moved into or restored to a list', function () {
    Http::fake();
    webhookFor($this->list);

    $card = app(CreateCard::class)->handle($this->user, $this->list, 'New');
    app(MoveCard::class)->handle($this->user, $card, $this->list, CardPlace::Top);
    app(MoveCard::class)->handle($this->user, $card, $this->quiet);
    app(MoveCard::class)->handle($this->user, $card, $this->list);
    app(ArchiveCard::class)->handle($this->user, $card);
    app(RestoreCard::class)->handle($this->user, $card);

    expect(landingReasons())->toBe(['created', 'moved', 'restored']);
    workQueue();
    Http::assertSentCount(3);
    expect(WebhookDelivery::where('status', DeliveryStatus::Delivered)->where('response_status', 200)->where('attempts', 1)->count())->toBe(3);
});

it('sends the cards of a restored project and of a deleted list', function () {
    webhookFor($this->list);
    $project = Project::factory()->create();
    Card::factory()->for($this->list, 'list')->for($project)->create();
    Card::factory()->for($this->quiet, 'list')->create();

    app(ArchiveProject::class)->handle($this->user, $project);
    app(RestoreProject::class)->handle($this->user, $project);
    app(DeleteList::class)->handle($this->user, $this->quiet, $this->list);

    expect(landingReasons())->toBe(['restored', 'moved']);
});

it('sends nothing when the switch is off or the webhook does not cover the list', function () {
    webhookFor($this->quiet);
    webhookFor($this->done);

    app(CreateCard::class)->handle($this->user, $this->quiet, 'New');
    app(CreateCard::class)->handle($this->user, $this->list, 'New');

    expect(WebhookDelivery::count())->toBe(0);
});

it('turns the switch on and off, and leaves it alone when a list is edited without it', function () {
    $list = app(CreateList::class)->handle($this->user, 'To do', Color::Teal, sendsLandingWebhooks: true);
    $update = fn (?bool $switch) => app(UpdateList::class)->handle($this->user, $list, 'Next', Color::Teal, false, $switch)->fresh()->sends_landing_webhooks;

    expect($list->fresh()->sends_landing_webhooks)->toBeTrue()
        ->and($update(null))->toBeTrue()
        ->and($update(false))->toBeFalse()
        ->and($update(null))->toBeFalse()
        ->and(app(CreateList::class)->handle($this->user, 'Later', Color::Teal)->fresh()->sends_landing_webhooks)->toBeFalse();
});

it('sends a blocked card once, when its last blocker is finished', function (string $how) {
    webhookFor($this->list);
    [$first, $last] = Card::factory()->count(2)->for($this->quiet, 'list')->create();
    $card = Card::factory()->for($this->quiet, 'list')->create();
    app(AddBlocker::class)->handle($this->user, $card, $first);
    app(AddBlocker::class)->handle($this->user, $card, $last);

    app(MoveCard::class)->handle($this->user, $card, $this->list);
    app(MoveCard::class)->handle($this->user, $first, $this->done);
    expect(WebhookDelivery::count())->toBe(0);

    $how === 'finished'
        ? app(MoveCard::class)->handle($this->user, $last, $this->done)
        : app(RemoveBlocker::class)->handle($this->user, $card, $last);
    app(ArchiveCard::class)->handle($this->user, $last);

    expect(landingReasons())->toBe(['unblocked'])->and(WebhookDelivery::sole()->card_id)->toBe($card->id);
})->with(['finished', 'removed']);

it('sends a card once when it lands together with its blocker', function () {
    $this->done->update(['sends_landing_webhooks' => true]);
    webhookFor($this->done);
    [$card, $blocker] = Card::factory()->count(2)->for($this->quiet, 'list')->create();
    app(AddBlocker::class)->handle($this->user, $card, $blocker);

    app(DeleteList::class)->handle($this->user, $this->quiet, $this->done);

    expect(landingReasons())->toBe(['moved', 'moved']);
});

it('sends names, keys and IDs with both signatures', function () {
    Http::fake();
    $this->freezeSecond();
    $webhook = webhookFor($this->list);
    $project = Project::factory()->create(['name' => 'Häfen/Example', 'repo' => 'github.com/example/app']);
    $builder = Agent::factory()->create(['name' => 'Builder'])->actingWith(ProjectAccess::everything());

    $card = app(CreateCard::class)->handle($builder, $this->list, 'Secret title', 'Secret text', $project);
    app(CreateCard::class)->handle($this->user, $this->list, 'Other');
    workQueue();

    [$request, $other] = Http::recorded()->map(fn (array $pair): Request => $pair[0])->all();
    $id = WebhookDelivery::orderBy('id')->first()->event_id;

    expect($request->url())->toBe($webhook->address)
        ->and($request->method())->toBe('POST')
        ->and($id)->toMatch('/^evt_[0-9A-Z]{26}$/')
        ->and(json_decode($request->body(), true))->toBe([
            'id' => $id,
            'type' => 'card.landed',
            'timestamp' => now()->toIso8601ZuluString(),
            'data' => [
                'reason' => 'created',
                'card' => ['key' => $card->key, 'url' => url("/cards/{$card->key}")],
                'list' => ['id' => $this->list->id, 'name' => 'Review'],
                'project' => ['id' => $project->id, 'name' => 'Häfen/Example', 'repo' => 'github.com/example/app'],
                'actor' => ['type' => 'agent', 'name' => 'Builder'],
            ],
        ])
        ->and($request->body())->not->toContain('Secret')
        ->and($request->header('Content-Type'))->toBe(['application/json'])
        ->and(json_decode($other->body(), true)['data'])->project->toBeNull()->actor->toBe(['type' => 'person', 'name' => 'Sam']);

    foreach (SignatureHeaders::for($webhook->secret, $id, now()->getTimestamp(), $request->body()) as $name => $value) {
        expect($request->header($name))->toBe([$value]);
    }
});

it('sends one event with the same id to every webhook that covers the list', function () {
    webhookFor($this->list);
    webhookFor($this->list);

    app(CreateCard::class)->handle($this->user, $this->list, 'New');

    expect(WebhookDelivery::count())->toBe(2)->and(WebhookDelivery::distinct()->count('event_id'))->toBe(1);
});

it('keeps to the project limits of a webhook', function () {
    [$allowed, $other] = Project::factory()->count(2)->create();
    $webhook = webhookFor($this->list, [$allowed]);
    webhookFor($this->list, []);

    foreach ([$allowed, $other, null] as $project) {
        app(CreateCard::class)->handle($this->user, $this->list, 'New', project: $project);
    }

    expect(WebhookDelivery::sole())->webhook_id->toBe($webhook->id)->project_id->toBe($allowed->id);
});

it('drops a waiting delivery when the webhook may no longer know about the project', function (bool $hasProject) {
    Http::fake(['*' => Http::response(status: 503)]);
    [$project, $other] = Project::factory()->count(2)->create();
    $webhook = webhookFor($this->list);
    app(CreateCard::class)->handle($this->user, $this->list, 'New', project: $hasProject ? $project : null);
    workQueue();

    $webhook->update(['has_project_limits' => true]);
    $webhook->limitedProjects()->attach($other);
    $this->travel(1)->minutes();
    workQueue();

    Http::assertSentCount(1);
    expect(WebhookDelivery::sole())->status->toBe(DeliveryStatus::Failed)->error->toContain('no longer allowed');
})->with(['with a project' => true, 'without a project' => false]);

it('drops a waiting delivery when the card went to a project the webhook may not know about', function () {
    Http::fake(['*' => Http::response(status: 503)]);
    [$allowed, $other] = Project::factory()->count(2)->create();
    webhookFor($this->list, [$allowed]);
    $card = app(CreateCard::class)->handle($this->user, $this->list, 'New', project: $allowed);
    workQueue();

    app(UpdateCard::class)->handle($this->user, $card, 1, 'New', null, $other);
    $this->travel(1)->minutes();
    workQueue();

    Http::assertSentCount(1);
    expect(WebhookDelivery::sole()->status)->toBe(DeliveryStatus::Failed);
});

it('saves the card change when the queue is down, and queues the delivery later', function () {
    Http::fake();
    Exceptions::fake();
    webhookFor($this->list);
    config(['queue.default' => 'broken', 'queue.connections.broken' => ['driver' => 'database', 'table' => 'missing', 'queue' => 'default']]);

    app(CreateCard::class)->handle($this->user, $this->list, 'New');
    Exceptions::assertReportedCount(1);
    config(['queue.default' => 'database']);

    $this->travel(14)->minutes();
    app(QueueOverdueDeliveries::class)->handle();
    expect(DB::table('jobs')->count())->toBe(0);

    $this->travel(1)->minutes();
    app(QueueOverdueDeliveries::class)->handle();
    app(QueueOverdueDeliveries::class)->handle();
    expect(DB::table('jobs')->count())->toBe(1);

    workQueue();
    expect(WebhookDelivery::sole()->status)->toBe(DeliveryStatus::Delivered);
    $this->artisan('schedule:list')->expectsOutputToContain('queue overdue webhook deliveries');
});

it('makes one attempt when a delivery has two jobs', function (int $status) {
    Http::fake(['*' => Http::response(status: $status)]);
    webhookFor($this->list);
    app(CreateCard::class)->handle($this->user, $this->list, 'New');
    SendWebhook::dispatch(WebhookDelivery::sole());

    workQueue();
    Http::assertSentCount(1);

    $this->travel(1)->minutes();
    workQueue();
    Http::assertSentCount($status === 503 ? 2 : 1);
})->with([200, 503]);

it('tries again on schedule with the same id and body, and a new timestamp and signature', function () {
    $this->freezeSecond();
    $statuses = [503, 408, 429, 500, 502, 504, 503];
    Http::fakeSequence()->pushStatus(503)->pushStatus(408)->pushStatus(429)->pushStatus(500)->pushStatus(502)->pushStatus(504)->pushStatus(503);
    $webhook = webhookFor($this->list);
    $card = app(CreateCard::class)->handle($this->user, $this->list, 'New');
    workQueue();

    foreach ([1, 5, 30, 2 * 60, 6 * 60, 12 * 60] as $retry => $minutes) {
        expect(WebhookDelivery::sole())->status->toBe(DeliveryStatus::Pending)
            ->attempts->toBe($retry + 1)
            ->response_status->toBe($statuses[$retry])
            ->next_attempt_at->equalTo(now()->addMinutes($minutes))->toBeTrue();

        $this->travel($minutes * 60 - 1)->seconds();
        workQueue();
        Http::assertSentCount($retry + 1);

        BoardList::whereKey($this->list)->update(['name' => "Renamed {$retry}"]);
        $this->travel(1)->seconds();
        workQueue();
        Http::assertSentCount($retry + 2);
    }

    expect(WebhookDelivery::sole())->status->toBe(DeliveryStatus::Failed)->attempts->toBe(7)->next_attempt_at->toBeNull()
        ->and(DB::table('jobs')->count())->toBe(0);

    $sent = Http::recorded()->map(fn (array $pair): Request => $pair[0]);
    expect($sent->map(fn (Request $request): string => $request->body())->unique())->toHaveCount(1)
        ->and($sent->map(fn (Request $request): string => $request->header('webhook-id')[0])->unique())->toHaveCount(1)
        ->and($sent->map(fn (Request $request): string => $request->header('webhook-timestamp')[0])->unique())->toHaveCount(7)
        ->and($sent->map(fn (Request $request): string => $request->header('webhook-signature')[0])->unique())->toHaveCount(7);

    $last = $sent->last();
    expect($last->header('webhook-signature')[0])->toBe(
        SignatureHeaders::for($webhook->secret, $last->header('webhook-id')[0], now()->getTimestamp(), $last->body())['webhook-signature'],
    );
});

it('stops trying once it is delivered', function () {
    Http::fakeSequence()->pushStatus(503)->pushStatus(204);
    webhookFor($this->list);
    app(CreateCard::class)->handle($this->user, $this->list, 'New');
    workQueue();
    $this->travel(1)->minutes();
    workQueue();

    expect(WebhookDelivery::sole())->status->toBe(DeliveryStatus::Delivered)->attempts->toBe(2)->response_status->toBe(204)
        ->and(DB::table('jobs')->count())->toBe(0);
});

it('tries again without a connection, and keeps the address out of the record and the log', function () {
    Http::fake(fn (Request $request) => throw new ConnectException("cURL error 28 for {$request->url()}", new PsrRequest('POST', $request->url())));
    webhookFor($this->list);
    app(CreateCard::class)->handle($this->user, $this->list, 'New');
    workQueue();

    expect(WebhookDelivery::sole())->status->toBe(DeliveryStatus::Pending)->error->toBe('No connection, or no answer in time.')
        ->and(DB::table('failed_jobs')->count())->toBe(0)
        ->and(DB::table('jobs')->count())->toBe(1)
        ->and(DB::table('jobs')->get()->toJson().DB::table('webhook_deliveries')->get()->toJson())->not->toContain('agents.example.com');
});

it('gives up at once on any other answer', function (int $status) {
    Http::fake(['*' => Http::response(status: $status, headers: ['Location' => 'https://other.example.com/'])]);
    webhookFor($this->list);
    app(CreateCard::class)->handle($this->user, $this->list, 'New');
    workQueue();

    Http::assertSentCount(1);
    expect(WebhookDelivery::sole())->status->toBe(DeliveryStatus::Failed)->response_status->toBe($status)
        ->and(DB::table('jobs')->count())->toBe(0);
})->with([301, 302, 307, 308, 400, 401, 404, 410]);

it('refuses a name that changed to a private address, and tries again when it is gone', function () {
    Http::fake();
    webhookFor($this->list);
    app(CreateCard::class)->handle($this->user, $this->list, 'New');
    app(CreateCard::class)->handle($this->user, $this->list, 'New');

    resolveNamesTo('127.0.0.1');
    Artisan::call('queue:work', ['--once' => true, '--sleep' => 0, '--memory' => 4096]);
    resolveNamesTo();
    workQueue();

    Http::assertNothingSent();
    [$private, $gone] = WebhookDelivery::orderBy('id')->get();
    expect($private)->status->toBe(DeliveryStatus::Failed)->error->toContain('private or local')
        ->and($gone)->status->toBe(DeliveryStatus::Pending)->error->toContain('No server');
});

it('connects to the address it checked, without a proxy or redirects', function () {
    resolveNamesTo('93.184.215.14', '2606:4700::1111');
    $used = [];
    Http::fake(function (Request $request, array $options) use (&$used) {
        $used = $options;
    });
    webhookFor($this->list);
    app(CreateCard::class)->handle($this->user, $this->list, 'New');
    workQueue();

    expect($used)
        ->toMatchArray(['proxy' => '', 'allow_redirects' => false])
        ->and($used['curl'])->toBe([CURLOPT_RESOLVE => ['agents.example.com:443:93.184.215.14,[2606:4700::1111]']]);
});

it('records a delivery only when the change is saved', function () {
    webhookFor($this->list);

    try {
        DB::transaction(function (): void {
            app(CreateCard::class)->handle($this->user, $this->list, 'New');
            expect(WebhookDelivery::count())->toBe(1);
            throw new RuntimeException;
        });
    } catch (RuntimeException) {
    }

    expect(WebhookDelivery::count())->toBe(0)->and(DB::table('jobs')->count())->toBe(0);
});

it('sends nothing for a webhook that was deleted', function () {
    Http::fake();
    app(CreateCard::class)->handle($this->user, $this->list, 'Before');
    $webhook = webhookFor($this->list);
    app(CreateCard::class)->handle($this->user, $this->list, 'New');

    app(DeleteWebhook::class)->handle($this->user, $webhook);
    workQueue();

    Http::assertNothingSent();
    expect(DB::table('failed_jobs')->count())->toBe(0)->and(WebhookDelivery::count())->toBe(0);
});

it('keeps deliveries for 30 days', function () {
    webhookFor($this->list);
    app(CreateCard::class)->handle($this->user, $this->list, 'New');
    $this->travel(1)->days();
    app(CreateCard::class)->handle($this->user, $this->list, 'New');
    $newest = WebhookDelivery::latest('id')->first();

    $this->travel(29)->days();
    $this->artisan('schedule:list')->expectsOutputToContain('model:prune')->assertSuccessful();
    Artisan::call('model:prune', ['--model' => [WebhookDelivery::class]]);

    expect(WebhookDelivery::sole()->is($newest))->toBeTrue();
});
