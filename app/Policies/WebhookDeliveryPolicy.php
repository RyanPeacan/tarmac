<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\WebhookEvent;
use App\Models\User;
use App\Models\WebhookDelivery;
use Illuminate\Auth\Access\Response;

class WebhookDeliveryPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->canAdministrate();
    }

    public function sendAgain(User $actor, WebhookDelivery $delivery): Response
    {
        return match (true) {
            ! $actor->isAdmin(), $delivery->event_type === WebhookEvent::Test => Response::deny(),
            $delivery->card === null => Response::deny('The card was deleted for good.'),
            $delivery->webhook->isPaused() => Response::deny('Resume the webhook first.'),
            $delivery->card->webhooks_paused_at !== null && ! $delivery->card->isOnBoard() => Response::deny("Webhooks are paused for {$delivery->card->key}. Restore the card and resume them first."),
            $delivery->card->webhooks_paused_at !== null => Response::deny("Webhooks are paused for {$delivery->card->key}. Resume them on the card first."),
            default => Response::allow(),
        };
    }
}
