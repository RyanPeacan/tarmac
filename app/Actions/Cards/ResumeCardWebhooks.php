<?php

declare(strict_types=1);

namespace App\Actions\Cards;

use App\Actions\Activity\RecordActivity;
use App\Actions\Board\BoardTransaction;
use App\Enums\ActivityEvent;
use App\Models\Card;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

class ResumeCardWebhooks
{
    public function __construct(
        private BoardTransaction $board,
        private RecordActivity $recordActivity,
    ) {}

    /**
     * Starts counting the card's deliveries again from zero.
     */
    public function handle(User $actor, Card $card): void
    {
        $this->board->run(function () use ($actor, $card): void {
            $card = Card::withTrashed()->findOrFail($card->id);
            Gate::forUser($actor)->authorize('resumeWebhooks', $card);

            if ($card->webhooks_paused_at === null) {
                return;
            }

            $card->forceFill(['webhooks_paused_at' => null, 'webhooks_resumed_at' => now()])->save();

            $this->recordActivity->handle(ActivityEvent::CardWebhooksResumed, $card, $actor);
        });
    }
}
