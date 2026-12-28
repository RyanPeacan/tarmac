<?php

declare(strict_types=1);

namespace App\Actions\Cards;

use App\Actions\Webhooks\RecordDeliveries;
use App\Enums\WebhookEvent;
use App\Models\Agent;
use App\Models\Card;
use App\Models\Comment;
use App\Models\User;
use App\Models\Webhook;
use App\Webhooks\CardData;
use Illuminate\Database\Eloquent\Builder;

class AnnounceComment
{
    public function __construct(private RecordDeliveries $recordDeliveries) {}

    /**
     * Sends a new comment to the webhooks of the agents that watch the card, and to those of
     * its list. Never wakes the agent that wrote it.
     *
     * Call it inside a BoardTransaction, after every change is saved, so a delivery
     * is recorded exactly when the change is.
     */
    public function handle(Comment $comment, Card $card, User|Agent $author): void
    {
        $watchers = $card->watchers()->get()->reject(fn (Agent $watcher): bool => $watcher->is($author));

        $webhooks = Webhook::query()
            ->active()
            ->where(fn (Builder $either) => $either
                ->whereHas('agents', fn (Builder $agents) => $agents->whereKey($watchers->modelKeys()))
                ->when($card->list->sends_comment_webhooks, fn (Builder $query) => $query
                    ->orWhereHas('lists', fn (Builder $lists) => $lists->whereKey($card->list_id))))
            ->with('agents')
            ->orderBy('id')
            ->get()
            ->filter(fn (Webhook $webhook): bool => $webhook->projectAccess()->allows($card->project_id))
            ->reject(fn (Webhook $webhook): bool => $webhook->agents->isNotEmpty()
                && $webhook->agents->every(fn (Agent $agent): bool => $agent->is($author)));

        $data = [...CardData::for($card, $card->list, $author), 'comment' => ['id' => $comment->id]];

        $this->recordDeliveries->handle(WebhookEvent::CommentCreated, fn (Webhook $webhook): array => [
            ...$data,
            'agents' => $watchers->intersect($webhook->agents)->pluck('name')->values()->all(),
        ], $webhooks, $card, $card->project_id);
    }
}
