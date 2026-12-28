<?php

declare(strict_types=1);

namespace App\Actions\Webhooks;

use App\Actions\Activity\RecordActivity;
use App\Enums\ActivityEvent;
use App\Enums\WebhookEvent;
use App\Jobs\SendWebhook;
use App\Models\Card;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class RecordDeliveries
{
    public function __construct(private RecordActivity $recordActivity) {}

    /**
     * Sends an event to each webhook. Pauses the webhooks of a card that has had too many,
     * and does nothing for a card where they are paused already.
     *
     * Webhooks that are told the same get the same event id. Others get their own, or a receiver
     * behind two of them would drop the second as a repeat.
     *
     * Call it inside a BoardTransaction, after every change is saved, so a delivery
     * is recorded exactly when the change is.
     *
     * @param  array<string, mixed>|Closure(Webhook): array<string, mixed>  $data  Without card text, which WebhookDelivery::bodyToSend() adds.
     * @param  Collection<int, Webhook>  $webhooks
     * @param  int|null  $projectId  The project the data is about.
     */
    public function handle(WebhookEvent $event, array|Closure $data, Collection $webhooks, ?Card $card = null, ?int $projectId = null): void
    {
        if ($webhooks->isEmpty() || $card?->webhooks_paused_at !== null) {
            return;
        }

        $ids = [];

        foreach ($webhooks as $webhook) {
            $told = $data instanceof Closure ? $data($webhook) : $data;
            $id = $ids[json_encode($told, JSON_THROW_ON_ERROR)] ??= 'evt_'.Str::ulid();

            /** @var WebhookDelivery $delivery */
            $delivery = $webhook->deliveries()->create([
                'event_id' => $id,
                'event_type' => $event,
                'card_id' => $card?->id,
                'project_id' => $projectId,
                'body' => json_encode([
                    'id' => $id,
                    'type' => $event,
                    'timestamp' => now()->toIso8601ZuluString(),
                    'data' => $told,
                ], WebhookDelivery::JSON_FLAGS),
                'next_attempt_at' => now(),
            ]);

            // The card change is saved by then, so a queue that is down must not fail it. QueueOverdueDeliveries tries again.
            DB::afterCommit(fn () => rescue(fn () => Bus::dispatch(new SendWebhook($delivery))));
        }

        if ($card?->hasTooManyDeliveries()) {
            $card->forceFill(['webhooks_paused_at' => now()])->save();
            $this->recordActivity->handle(ActivityEvent::CardWebhooksPaused, $card, null);
        }
    }
}
