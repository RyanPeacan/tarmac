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

class RestoreCard
{
    public function __construct(
        private BoardTransaction $board,
        private CardPositions $positions,
        private RecordActivity $recordActivity,
        private AnnounceLandedCard $announceLanded,
    ) {}

    /**
     * Brings a card back from the archive or the trash, to the bottom of its list.
     */
    public function handle(User|Agent $actor, Card $card): Card
    {
        return $this->board->run(function () use ($actor, $card): Card {
            $card = Card::withTrashed()->findOrFail($card->id);
            Gate::forUser($actor)->authorize('restore', $card);

            $card->forceFill([
                'archived_at' => null,
                'deleted_at' => null,
                'position' => $this->positions->bottom($card->list),
            ])->save();

            $this->recordActivity->handle(ActivityEvent::CardRestored, $card, $actor, ['list' => $card->list->name]);
            $this->announceLanded->handle($card, $card->list, LandingReason::Restored, $actor);

            return $card;
        });
    }
}
