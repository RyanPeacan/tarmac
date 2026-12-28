<?php

declare(strict_types=1);

namespace App\Actions\Lists;

use App\Actions\Activity\RecordActivity;
use App\Actions\Board\BoardTransaction;
use App\Actions\Cards\AnnounceFinishedCards;
use App\Actions\Cards\AnnounceLandedCard;
use App\Actions\Cards\CardPositions;
use App\Enums\ActivityEvent;
use App\Enums\LandingReason;
use App\Exceptions\ListNotEmptyException;
use App\Models\BoardList;
use App\Models\Card;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

class DeleteList
{
    public function __construct(
        private BoardTransaction $board,
        private CardPositions $positions,
        private RecordActivity $recordActivity,
        private AnnounceLandedCard $announceLanded,
        private AnnounceFinishedCards $announceFinished,
    ) {}

    /**
     * @param  BoardList|null  $destination  Where its cards go, in the same order. Required when it has any.
     *
     * @throws ListNotEmptyException
     */
    public function handle(User $actor, BoardList $list, ?BoardList $destination = null): void
    {
        $this->board->run(function () use ($actor, $list, $destination): void {
            $list = BoardList::query()->findOrFail($list->id);
            Gate::forUser($actor)->authorize('delete', $list);

            $count = $list->cards()->withTrashed()->count();

            if ($count > 0) {
                if ($destination === null || $destination->is($list)) {
                    throw new ListNotEmptyException;
                }

                $destination = BoardList::query()->findOrFail($destination->id);
                Gate::forUser($actor)->authorize('sendMore', $destination);
                $this->moveCards($actor, $list, $destination);
            }

            $list->delete();

            $this->recordActivity->handle(ActivityEvent::ListDeleted, $list, $actor, $count > 0
                ? ['cards' => $count, 'moved_to' => $destination->name]
                : []);
        });
    }

    private function moveCards(User $actor, BoardList $list, BoardList $destination): void
    {
        $landing = $list->cards()->onBoard()->ordered()->pluck('id');
        $shift = $this->positions->bottom($destination) - (int) $list->cards()->withTrashed()->min('position');

        $list->cards()->withTrashed()->increment('position', $shift, [
            'list_id' => $destination->id,
            'claimed_by' => null,
            'claim_active_at' => null,
        ]);

        $cards = Card::query()->whereKey($landing)->with('project.links')->ordered()->get();

        foreach ($cards as $card) {
            $this->announceLanded->handle($card, $destination, LandingReason::Moved, $actor);
        }

        if ($destination->is_finished && ! $list->is_finished) {
            $this->announceFinished->authorize($cards, $actor);
            $this->announceFinished->handle($cards, $actor);
        }
    }
}
