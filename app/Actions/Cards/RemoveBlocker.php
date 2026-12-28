<?php

declare(strict_types=1);

namespace App\Actions\Cards;

use App\Actions\Activity\RecordActivity;
use App\Actions\Board\BoardTransaction;
use App\Enums\ActivityEvent;
use App\Enums\LandingReason;
use App\Models\Agent;
use App\Models\Card;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

class RemoveBlocker
{
    public function __construct(
        private BoardTransaction $board,
        private RecordActivity $recordActivity,
        private AnnounceLandedCard $announceLanded,
    ) {}

    public function handle(User|Agent $actor, Card $card, Card $blocker): void
    {
        $this->board->run(function () use ($actor, $card, $blocker): void {
            $card = Card::withTrashed()->findOrFail($card->id);
            $blocker = Card::withTrashed()->findOrFail($blocker->id);
            Gate::forUser($actor)->authorize('update', $card);
            Gate::forUser($actor)->authorize('view', $blocker);

            $wasBlocked = $card->isBlocked();

            if ($card->blockers()->detach($blocker) === 0) {
                return;
            }

            $this->recordActivity->handle(ActivityEvent::BlockerRemoved, $card, $actor, ['blocker' => $blocker->key]);

            if ($wasBlocked && ! $card->isBlocked()) {
                $this->announceLanded->handle($card, $card->list, LandingReason::Unblocked, $actor);
            }
        });
    }
}
