<?php

declare(strict_types=1);

namespace App\Actions\Cards;

use App\Enums\LandingReason;
use App\Enums\WebhookEvent;
use App\Events\CardLanded;
use App\Filament\Pages\ShowCard;
use App\Jobs\SendWebhook;
use App\Models\Agent;
use App\Models\BoardList;
use App\Models\Card;
use App\Models\User;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AnnounceLandedCard
{
    /**
     * Call it inside a BoardTransaction, after every change is saved, so a delivery
     * is recorded exactly when the change is.
     */
    public function handle(Card $card, BoardList $list, LandingReason $reason, User|Agent $actor): void
    {
        CardLanded::dispatch($card, $list, $reason, $actor);

        // A blocked card lands again once its last blocker is finished.
        if (! $list->sends_landing_webhooks || $card->isBlocked()) {
            return;
        }

        $webhooks = Webhook::query()
            ->whereRelation('lists', 'lists.id', $list->id)
            ->get()
            ->filter(fn (Webhook $webhook): bool => $webhook->projectAccess()->allows($card->project_id));

        if ($webhooks->isEmpty()) {
            return;
        }

        $id = 'evt_'.Str::ulid();
        $body = json_encode([
            'id' => $id,
            'type' => WebhookEvent::CardLanded,
            'timestamp' => now()->toIso8601ZuluString(),
            'data' => [
                'reason' => $reason,
                'card' => ['key' => $card->key, 'url' => ShowCard::getUrl(['cardKey' => $card->key])],
                'list' => $list->only(['id', 'name']),
                'project' => $card->project?->only(['id', 'name', 'repo']),
                'actor' => ['type' => $actor instanceof Agent ? 'agent' : 'person', 'name' => $actor->name],
            ],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        foreach ($webhooks as $webhook) {
            /** @var WebhookDelivery $delivery */
            $delivery = $webhook->deliveries()->create([
                'event_id' => $id,
                'event_type' => WebhookEvent::CardLanded,
                'card_id' => $card->id,
                'project_id' => $card->project_id,
                'body' => $body,
                'next_attempt_at' => now(),
            ]);

            // The card change is saved by then, so a queue that is down must not fail it. QueueOverdueDeliveries tries again.
            DB::afterCommit(fn () => rescue(fn () => Bus::dispatch(new SendWebhook($delivery))));
        }
    }
}
