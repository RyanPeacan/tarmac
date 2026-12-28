<?php

declare(strict_types=1);

namespace App\Actions\Cards;

use App\Actions\Webhooks\RecordDeliveries;
use App\Enums\DeliveryStatus;
use App\Enums\LandingReason;
use App\Enums\WebhookEvent;
use App\Models\Agent;
use App\Models\BoardList;
use App\Models\Card;
use App\Models\User;
use App\Models\Webhook;
use App\Webhooks\CardData;
use Illuminate\Database\Eloquent\Builder;

class SendLandedCard
{
    public function __construct(private RecordDeliveries $recordDeliveries) {}

    /**
     * Sends the card to every webhook that covers its list and project. Call it inside a BoardTransaction.
     *
     * The list's timer skips a webhook that is still trying an earlier delivery of this card,
     * or they would pile up while its receiver is down.
     *
     * @param  User|Agent|null  $actor  Null when the list's timer sends it.
     */
    public function handle(Card $card, BoardList $list, LandingReason $reason, User|Agent|null $actor): void
    {
        $webhooks = $list->webhooks()
            ->active()
            ->when($actor === null, fn (Builder $query) => $query->whereDoesntHave(
                'deliveries',
                fn (Builder $deliveries) => $deliveries->whereBelongsTo($card)->where('event_type', WebhookEvent::CardLanded)->where('status', DeliveryStatus::Pending),
            ))
            ->get()
            ->filter(fn (Webhook $webhook): bool => $webhook->projectAccess()->allows($card->project_id));

        $this->recordDeliveries->handle(WebhookEvent::CardLanded, [
            'reason' => $reason,
            ...CardData::for($card, $list, $actor),
        ], $webhooks, $card, $card->project_id);
    }
}
