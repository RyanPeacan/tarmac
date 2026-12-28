<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Enums\Role;
use App\Models\BoardList;
use App\Models\Card;
use App\Models\User;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use Illuminate\Contracts\Database\Eloquent\Builder;

/**
 * Describes users, lists and webhooks to an admin token. Never a webhook's address or secret,
 * nor an invite link.
 */
final readonly class AdminAnswers
{
    public const array WEBHOOK_RELATIONS = ['lists', 'agents', 'limitedProjects', 'latestDelivery.card'];

    /**
     * @return array<string, mixed>
     */
    public function user(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role->value,
            'status' => $user->status->value,
            'two_factor_login' => $user->app_authentication_secret !== null,
            'all_projects' => $user->role === Role::Admin || ! $user->has_project_limits,
            'invite_expires_at' => $user->invite_expires_at?->toIso8601ZuluString(),
        ];
    }

    /**
     * @return list<array<string, mixed>> Every list, in order.
     */
    public function lists(): array
    {
        $lists = BoardList::query()->ordered()->withCount(['cards' => function (Builder $cards): void {
            /** @var \Illuminate\Database\Eloquent\Builder<Card> $cards */
            $cards->onBoard();
        }])->get();

        return array_values($lists->map(fn (BoardList $list): array => [
            'id' => $list->id,
            'name' => $list->name,
            'color' => $list->color->value,
            'finished' => $list->is_finished,
            'sends_landing_webhooks' => $list->sends_landing_webhooks,
            'resend_minutes' => $list->resend_minutes,
            'sends_comment_webhooks' => $list->sends_comment_webhooks,
            'cards' => (int) $list->getAttribute('cards_count'),
        ])->all());
    }

    /**
     * @return array<string, mixed>
     */
    public function webhook(Webhook $webhook): array
    {
        $webhook->loadMissing(self::WEBHOOK_RELATIONS);

        return [
            'id' => $webhook->id,
            'name' => $webhook->name,
            'host' => $webhook->host(),
            'lists' => $webhook->lists->map->only(['id', 'name'])->all(),
            'agents' => $webhook->agents->map->only(['id', 'name'])->all(),
            'all_projects' => ! $webhook->has_project_limits,
            'projects' => $webhook->limitedProjects->map->only(['id', 'name'])->all(),
            'includes_card_text' => $webhook->includes_text,
            'paused' => $webhook->isPaused(),
            'pause_reason' => $webhook->pause_reason,
            'failures_in_a_row' => $webhook->failures,
            'last_delivery' => $webhook->latestDelivery === null ? null : $this->delivery($webhook->latestDelivery),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function delivery(WebhookDelivery $delivery): array
    {
        return [
            'event_id' => $delivery->event_id,
            'event' => $delivery->event_type->value,
            'card' => $delivery->card?->key,
            'status' => $delivery->status->value,
            'answer' => $delivery->outcome(),
            'attempts' => $delivery->attempts,
            'created_at' => $delivery->created_at->toIso8601ZuluString(),
            'last_attempt_at' => $delivery->last_attempt_at?->toIso8601ZuluString(),
            'next_attempt_at' => $delivery->next_attempt_at?->toIso8601ZuluString(),
        ];
    }
}
