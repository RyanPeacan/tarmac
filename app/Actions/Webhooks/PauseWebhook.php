<?php

declare(strict_types=1);

namespace App\Actions\Webhooks;

use App\Actions\Activity\RecordActivity;
use App\Actions\Board\BoardTransaction;
use App\Enums\ActivityEvent;
use App\Enums\DeliveryStatus;
use App\Enums\WebhookEvent;
use App\Models\User;
use App\Models\Webhook;
use Illuminate\Support\Facades\Gate;

class PauseWebhook
{
    public function __construct(
        private BoardTransaction $board,
        private RecordActivity $recordActivity,
    ) {}

    /**
     * Also gives up on the deliveries that are still waiting, except tests.
     *
     * @param  User|null  $actor  Null when Tarmac pauses it, for the reason given.
     */
    public function handle(?User $actor, Webhook $webhook, ?string $reason = null): void
    {
        $this->board->run(function () use ($actor, $webhook, $reason): void {
            $webhook = Webhook::query()->findOrFail($webhook->id);

            if ($actor !== null) {
                Gate::forUser($actor)->authorize('update', $webhook);
            }

            if ($webhook->isPaused()) {
                return;
            }

            $webhook->forceFill(['paused_at' => now(), 'pause_reason' => $reason])->save();
            $webhook->deliveries()
                ->where('status', DeliveryStatus::Pending)
                ->where('event_type', '!=', WebhookEvent::Test)
                ->update(['status' => DeliveryStatus::Failed, 'error' => 'The webhook was paused.', 'next_attempt_at' => null]);

            $this->recordActivity->handle(ActivityEvent::WebhookPaused, $webhook, $actor, ['reason' => $reason]);
        });
    }
}
