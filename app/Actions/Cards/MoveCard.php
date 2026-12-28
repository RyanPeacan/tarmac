<?php

declare(strict_types=1);

namespace App\Actions\Cards;

use App\Actions\Activity\RecordActivity;
use App\Actions\Board\BoardTransaction;
use App\Enums\ActivityEvent;
use App\Enums\CardPlace;
use App\Enums\LandingReason;
use App\Exceptions\InvalidPlaceException;
use App\Models\Agent;
use App\Models\BoardList;
use App\Models\Card;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;

class MoveCard
{
    public function __construct(
        private BoardTransaction $board,
        private CardPositions $positions,
        private RecordActivity $recordActivity,
        private AnnounceLandedCard $announceLanded,
        private AnnounceFinishedCards $announceFinished,
    ) {}

    /**
     * @param  Card|null  $anchor  The card to place it before or after.
     *
     * @throws InvalidPlaceException
     */
    public function handle(User|Agent $actor, Card $card, BoardList $list, CardPlace $place = CardPlace::Bottom, ?Card $anchor = null): Card
    {
        return $this->board->run(function () use ($actor, $card, $list, $place, $anchor): Card {
            $card = Card::withTrashed()->findOrFail($card->id);
            Gate::forUser($actor)->authorize('move', $card);

            $from = $card->list;
            $list = BoardList::query()->findOrFail($list->id);

            if ($anchor !== null) {
                $anchor = $list->cards()->onBoard()->visibleTo($actor)->whereKeyNot($card->id)->find($anchor->id)
                    ?? throw new InvalidPlaceException;
            }

            $wasUnfinished = $card->isUnfinished();
            $position = $this->positions->find($card, $list, $place, $anchor);

            // Making room may have renumbered this card as well.
            $card->refresh();
            $card->position = $position;
            $card->list()->associate($list);

            if (! $from->is($list)) {
                $card->endClaim();
            }

            $card->save();

            if ($from->is($list)) {
                $this->recordActivity->handle(ActivityEvent::CardReordered, $card, $actor, ['list' => $list->name]);

                return $card;
            }

            $this->recordActivity->handle(ActivityEvent::CardMoved, $card, $actor, [
                'from' => $from->name,
                'to' => $list->name,
            ]);
            $this->announceLanded->handle($card, $list, LandingReason::Moved, $actor);

            if ($wasUnfinished && $list->is_finished) {
                $this->announceFinished->handle(new Collection([$card]), $actor);
            }

            return $card;
        });
    }
}
