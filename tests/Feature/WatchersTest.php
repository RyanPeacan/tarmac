<?php

declare(strict_types=1);

use App\Access\ProjectAccess;
use App\Actions\Cards\AddComment;
use App\Actions\Cards\ArchiveCard;
use App\Actions\Cards\ClaimCard;
use App\Actions\Cards\DeleteCard;
use App\Actions\Cards\RestoreCard;
use App\Actions\Cards\SendCardsAgain;
use App\Actions\Cards\UnwatchCard;
use App\Actions\Cards\UpdateComment;
use App\Actions\Cards\WatchCard;
use App\Actions\Lists\CreateList;
use App\Actions\Lists\UpdateList;
use App\Actions\Webhooks\PauseWebhook;
use App\Actions\Webhooks\SendDeliveryAgain;
use App\Actions\Webhooks\UpdateWebhook;
use App\Enums\ActivityEvent;
use App\Enums\Color;
use App\Enums\WebhookEvent;
use App\Filament\Pages\ShowCard;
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

use function Pest\Laravel\actingAs;
use function Pest\Livewire\livewire;

beforeEach(function () {
    config(['queue.default' => 'database']);
    resolveNamesTo('93.184.215.14');
    Http::preventStrayRequests();
    $this->user = User::factory()->admin()->create(['name' => 'Sam']);
    $this->builder = Agent::factory()->create(['name' => 'Builder'])->actingWith(ProjectAccess::everything());
    $this->reviewer = Agent::factory()->create(['name' => 'Reviewer'])->actingWith(ProjectAccess::everything());
    $this->list = BoardList::factory()->create(['name' => 'Review']);
    $this->project = Project::factory()->create();
    $this->card = Card::factory()->for($this->list, 'list')->for($this->project)->create(['title' => 'Show tide times']);
});

/**
 * @param  list<Project>|null  $projects
 */
function webhookWaking(array $agents, ?array $projects = null): Webhook
{
    $webhook = Webhook::factory()->create(['has_project_limits' => $projects !== null]);
    $webhook->agents()->attach(array_column($agents, 'id'));
    $webhook->limitedProjects()->attach(array_column($projects ?? [], 'id'));

    return $webhook;
}

function commentBy(User|Agent $author, string $text = 'Ready for you'): void
{
    app(AddComment::class)->handle($author, test()->card, $text);
}

/**
 * @return list<list<string>> The agents to wake, for each delivery.
 */
function woken(?Webhook $webhook = null): array
{
    return WebhookDelivery::when($webhook)->where('webhook_id', $webhook?->id)->orderBy('id')->get()
        ->map(fn (WebhookDelivery $delivery): array => json_decode($delivery->body)->data->agents)
        ->all();
}

describe('watching', function () {
    it('lets an agent add and remove only itself, also on a card another agent holds', function () {
        app(ClaimCard::class)->handle($this->reviewer, $this->card);

        app(WatchCard::class)->handle($this->builder, $this->card, $this->builder);
        app(WatchCard::class)->handle($this->builder, $this->card, $this->builder);
        expect($this->card->watchers()->pluck('name')->all())->toBe(['Builder'])
            ->and(fn () => app(WatchCard::class)->handle($this->builder, $this->card, $this->reviewer))->toThrow(AuthorizationException::class)
            ->and(fn () => app(UnwatchCard::class)->handle($this->reviewer, $this->card, $this->builder))->toThrow(AuthorizationException::class)
            ->and($this->card->watchers()->pluck('name')->all())->toBe(['Builder']);

        app(UnwatchCard::class)->handle($this->builder, $this->card, $this->builder);
        app(UnwatchCard::class)->handle($this->builder, $this->card, $this->builder);
        expect($this->card->watchers()->exists())->toBeFalse()
            ->and(Activity::whereIn('event', [ActivityEvent::WatcherAdded, ActivityEvent::WatcherRemoved])->orderBy('id')->get()->map(fn (Activity $activity) => [$activity->actor_name, $activity->event, $activity->detail()])->all())
            ->toBe([['Builder', ActivityEvent::WatcherAdded, 'Builder'], ['Builder', ActivityEvent::WatcherRemoved, 'Builder']]);
    });

    it('refuses a card that is hidden or off the board', function () {
        $limited = limitedTo(Project::factory()->create());
        $this->builder->actingWith(ProjectAccess::only([]));
        app(WatchCard::class)->handle($this->user, $this->card, $this->reviewer);

        expect(fn () => app(WatchCard::class)->handle($limited, $this->card, $this->builder))->toThrow(AuthorizationException::class)
            ->and(fn () => app(UnwatchCard::class)->handle($limited, $this->card, $this->reviewer))->toThrow(AuthorizationException::class)
            ->and(fn () => app(WatchCard::class)->handle($this->builder, $this->card, $this->builder))->toThrow(AuthorizationException::class);

        app(ArchiveCard::class)->handle($this->user, $this->card);
        expect(fn () => app(WatchCard::class)->handle($this->user, $this->card, $this->builder))->toThrow(AuthorizationException::class)
            ->and($this->card->watchers()->pluck('name')->all())->toBe(['Reviewer']);
    });

    it('lets a person add and remove any agent on the card screen', function () {
        actingAs(limitedTo($this->project));
        $page = livewire(ShowCard::class, ['cardKey' => $this->card->key])
            ->callAction('addWatcher', ['agent' => $this->reviewer->id])
            ->assertHasNoFormErrors()
            ->assertSeeHtml('Remove watcher Reviewer');

        $page->callAction('addWatcher', ['agent' => $this->reviewer->id])->assertHasFormErrors(['agent'])
            ->setActionData(['agent' => $this->builder->id])
            ->callMountedAction()
            ->assertHasNoFormErrors()
            ->assertDontSeeHtml('card-add-watcher');
        expect($this->card->watchers()->pluck('name')->all())->toBe(['Builder', 'Reviewer']);

        $page->call('removeWatcher', $this->reviewer->id)->assertDontSeeHtml('Remove watcher Reviewer');
        expect($this->card->watchers()->pluck('name')->all())->toBe(['Builder']);

        app(ArchiveCard::class)->handle($this->user, $this->card);
        $page->call('$refresh')->assertSee('Builder')->assertDontSeeHtml(['Remove watcher', 'card-add-watcher']);
        $page->call('removeWatcher', $this->builder->id);
        expect($this->card->watchers()->count())->toBe(1);
    });

    it('acts for the agent the token names, and shows the watchers in get_card', function () {
        [, $secret] = makeToken([$this->builder, $this->reviewer]);

        expect(toolError($secret, 'watch_card', ['card' => $this->card->key]))->toContain('Say which agent is acting')
            ->and(toolAnswer($secret, 'watch_card', ['card' => $this->card->key, 'agent' => 'Reviewer'])['watchers'])->toBe(['Reviewer'])
            ->and(toolAnswer($secret, 'unwatch_card', ['card' => $this->card->key, 'agent' => 'Builder'])['watchers'])->toBe(['Reviewer'])
            ->and(toolAnswer($secret, 'get_card', ['card' => $this->card->key])['card']['watchers'])->toBe(['Reviewer']);

        app(ArchiveCard::class)->handle($this->user, $this->card);
        expect(toolError($secret, 'watch_card', ['card' => $this->card->key, 'agent' => 'Builder']))->toContain('is archived');
    });
});

describe('comment alerts', function () {
    it('reaches every working webhook that includes a watcher and covers the project', function () {
        $this->card->watchers()->attach($this->reviewer);
        $all = webhookWaking([$this->reviewer]);
        $covered = webhookWaking([$this->builder, $this->reviewer], [$this->project]);
        webhookWaking([$this->reviewer], [Project::factory()->create()]);
        webhookWaking([$this->builder]);
        webhookFor($this->list);
        app(PauseWebhook::class)->handle($this->user, webhookWaking([$this->reviewer]));

        commentBy($this->builder);

        expect(WebhookDelivery::orderBy('id')->pluck('webhook_id')->all())->toBe([$all->id, $covered->id])
            ->and(woken())->toBe([['Reviewer'], ['Reviewer']]);
    });

    it('goes to the webhooks of a list only while its switch is on', function () {
        $webhook = webhookFor($this->list);
        webhookFor($this->list, [Project::factory()->create()]);
        webhookFor(BoardList::factory()->create(['sends_comment_webhooks' => true]));
        $switch = fn (?bool $isOn) => app(UpdateList::class)->handle($this->user, $this->list, 'Review', Color::Teal, false, sendsCommentWebhooks: $isOn);

        commentBy($this->user);
        $switch(true);
        commentBy($this->user);
        $switch(null);
        commentBy($this->builder);
        $switch(false);
        commentBy($this->user);

        expect(woken())->toBe([[], []])->and(woken($webhook))->toHaveCount(2)
            ->and(app(CreateList::class)->handle($this->user, 'Later', Color::Teal)->fresh()->sends_comment_webhooks)->toBeFalse();
    });

    it('never wakes the agent that wrote the comment', function () {
        $this->list->update(['sends_comment_webhooks' => true]);
        $this->card->watchers()->attach([$this->builder->id, $this->reviewer->id]);
        $own = webhookWaking([$this->builder]);
        $own->lists()->attach($this->list);
        $both = webhookWaking([$this->builder, $this->reviewer]);

        commentBy($this->builder);
        expect(woken($own))->toBe([])->and(woken($both))->toBe([['Reviewer']]);

        commentBy($this->reviewer);
        expect(woken($own))->toBe([['Builder']])->and(woken($both))->toBe([['Reviewer'], ['Builder']]);
    });

    it('does not mix up an agent and a person with the same ID', function () {
        $person = User::find($this->builder->id) ?? User::factory()->create(['id' => $this->builder->id]);
        $this->card->watchers()->attach($this->builder);
        webhookWaking([$this->builder]);

        commentBy($person);

        expect(woken())->toBe([['Builder']]);
    });

    it('sends one delivery per webhook, which names every watcher it wakes', function () {
        $this->list->update(['sends_comment_webhooks' => true]);
        $this->card->watchers()->attach([$this->builder->id, $this->reviewer->id]);
        $both = webhookWaking([$this->reviewer, $this->builder, Agent::factory()->create()]);
        $both->lists()->attach($this->list);
        $one = webhookWaking([$this->builder]);
        $same = webhookWaking([$this->builder]);

        commentBy($this->user);

        $ids = WebhookDelivery::pluck('event_id', 'webhook_id');
        expect(woken($both))->toBe([['Builder', 'Reviewer']])
            ->and(WebhookDelivery::count())->toBe(3)
            ->and($ids[$both->id])->not->toBe($ids[$one->id])
            ->and($ids[$one->id])->toBe($ids[$same->id]);
    });

    it('sends nothing for a repeated request or an edit', function () {
        $this->card->watchers()->attach($this->reviewer);
        webhookWaking([$this->reviewer]);
        [, $secret] = makeToken([$this->builder]);
        $arguments = ['card' => $this->card->key, 'text' => 'Ready', 'request_id' => 'a'];

        toolAnswer($secret, 'add_comment', $arguments);
        toolAnswer($secret, 'add_comment', $arguments);
        app(UpdateComment::class)->handle($this->builder, $this->card->comments()->sole(), 'Really ready');

        expect(WebhookDelivery::count())->toBe(1);
    });

    it('counts towards the limit of the card', function () {
        config(['tarmac.card_webhook_limit' => 3]);
        $this->card->watchers()->attach([$this->builder->id, $this->reviewer->id]);
        webhookWaking([$this->builder, $this->reviewer]);

        foreach ([$this->builder, $this->reviewer, $this->builder, $this->reviewer] as $author) {
            commentBy($author);
        }

        expect(woken())->toBe([['Reviewer'], ['Builder'], ['Reviewer']])
            ->and($this->card->fresh()->webhooks_paused_at)->not->toBeNull();
    });

    it('sends names, keys and IDs, and sends again with a new id', function () {
        Http::fake();
        $this->freezeSecond();
        $this->card->watchers()->attach($this->reviewer);
        webhookWaking([$this->reviewer]);
        commentBy($this->builder, 'Classified words');
        $delivery = WebhookDelivery::sole();

        expect(json_decode($delivery->body, true))->toBe([
            'id' => $delivery->event_id,
            'type' => 'comment.created',
            'timestamp' => now()->toIso8601ZuluString(),
            'data' => [
                'card' => ['key' => $this->card->key, 'url' => ShowCard::getUrl(['cardKey' => $this->card->key])],
                'list' => ['id' => $this->list->id, 'name' => 'Review'],
                'project' => [...$this->project->only(['id', 'name', 'repo']), 'links' => []],
                'actor' => ['type' => 'agent', 'name' => 'Builder'],
                'comment' => ['id' => $this->card->comments()->sole()->id],
                'agents' => ['Reviewer'],
            ],
        ]);

        app(SendDeliveryAgain::class)->handle($this->user, $delivery);
        $again = WebhookDelivery::latest('id')->first();
        expect($again->event_id)->not->toBe($delivery->event_id)
            ->and(json_decode($again->body, true)['data'])->toBe(json_decode($delivery->body, true)['data']);

        workQueue();
        Http::assertSentCount(2);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->body(), 'Classified') || str_contains($request->body(), 'tide'));
    });

    it('does not hold up a card that its list sends again', function () {
        $this->list->update(['sends_landing_webhooks' => true, 'sends_comment_webhooks' => true, 'resend_minutes' => 15]);
        webhookFor($this->list);
        $this->card->forceFill(['announced_at' => now()])->save();
        $this->travel(15)->minutes();
        commentBy($this->user);

        app(SendCardsAgain::class)->handle();

        expect(WebhookDelivery::orderBy('id')->pluck('event_type')->all())->toBe([WebhookEvent::CommentCreated, WebhookEvent::CardLanded]);
    });
});

describe('card text', function () {
    beforeEach(function () {
        Http::fake();
        $this->card->watchers()->attach($this->reviewer);
        $this->webhook = webhookWaking([$this->reviewer]);
        $this->include = fn (?bool $isOn) => app(UpdateWebhook::class)->handle($this->user, $this->webhook, 'Reviewer', $this->webhook->address, [], [$this->reviewer->id], null, $isOn);
        $this->sent = function (): array {
            workQueue();

            return json_decode(Http::recorded()->last()[0]->body(), true);
        };
    });

    it('is sent, signed and never stored when the switch is on', function () {
        ($this->include)(true);
        ($this->include)(null);
        commentBy($this->builder, 'Ready – <b>"look"</b>');
        $stored = WebhookDelivery::sole();
        $sent = ($this->sent)();

        expect($sent['data']['card']['title'])->toBe('Show tide times')
            ->and($sent['data']['comment'])->toBe(['id' => $this->card->comments()->sole()->id, 'text' => 'Ready – <b>"look"</b>'])
            ->and($sent['id'])->toBe($stored->event_id)
            ->and($stored->fresh()->body)->not->toContain('tide')->not->toContain('look');

        $request = Http::recorded()->last()[0];
        expect($request->header('X-Tarmac-Signature')[0])->toBe('sha256='.hash_hmac('sha256', $request->body(), $this->webhook->secret));
    });

    it('stays out of deliveries that go after the switch is turned off', function () {
        ($this->include)(true);
        commentBy($this->builder);
        ($this->include)(false);

        expect(($this->sent)()['data'])->card->not->toHaveKey('title')->comment->not->toHaveKey('text');

        app(SendDeliveryAgain::class)->handle($this->user, WebhookDelivery::sole());
        expect(($this->sent)()['data'])->card->not->toHaveKey('title')->comment->not->toHaveKey('text');
        Http::assertSentCount(2);
    });

    it('leaves out a comment that was deleted before it was sent', function () {
        ($this->include)(true);
        commentBy($this->builder, 'A mistake');
        $this->card->comments()->delete();

        expect(($this->sent)()['data']['comment']['text'])->toBeNull();
    });

    it('stays out of deliveries for a card in the trash', function () {
        ($this->include)(true);
        commentBy($this->builder);
        app(DeleteCard::class)->handle($this->user, $this->card);

        expect(($this->sent)()['data'])->card->not->toHaveKey('title')->comment->not->toHaveKey('text');
    });

    it('sends only the title when a card lands', function () {
        $this->list->update(['sends_landing_webhooks' => true]);
        $this->webhook->lists()->attach($this->list);
        $this->webhook->update(['includes_text' => true]);

        app(ArchiveCard::class)->handle($this->user, $this->card);
        app(RestoreCard::class)->handle($this->user, $this->card);

        expect(($this->sent)()['data'])->card->title->toBe('Show tide times')->not->toHaveKey('comment');
    });
});
