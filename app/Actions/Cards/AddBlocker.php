<?php

declare(strict_types=1);

namespace App\Actions\Cards;

use App\Actions\Activity\RecordActivity;
use App\Actions\Board\BoardTransaction;
use App\Enums\ActivityEvent;
use App\Exceptions\CircularBlockerException;
use App\Exceptions\LimitReachedException;
use App\Models\Agent;
use App\Models\Card;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class AddBlocker
{
    public function __construct(
        private BoardTransaction $board,
        private RecordActivity $recordActivity,
    ) {}

    /**
     * @param  Card  $blocker  The card that has to be finished first.
     *
     * @throws CircularBlockerException
     * @throws LimitReachedException
     */
    public function handle(User|Agent $actor, Card $card, Card $blocker): void
    {
        $this->board->run(function () use ($actor, $card, $blocker): void {
            $card = Card::withTrashed()->findOrFail($card->id);
            $blocker = Card::query()->findOrFail($blocker->id);
            Gate::forUser($actor)->authorize('update', $card);
            Gate::forUser($actor)->authorize('view', $blocker);

            $this->refuseCircle($card, $blocker);

            if ($card->blockers()->whereKey($blocker->id)->exists()) {
                return;
            }

            if ($card->blockers()->withTrashed()->count() >= Card::MOST_PARTS) {
                throw LimitReachedException::card('blockers');
            }

            if ($blocker->blocks()->withTrashed()->count() >= Card::MOST_PARTS) {
                throw LimitReachedException::blocks($blocker);
            }

            $card->blockers()->attach($blocker);

            $this->recordActivity->handle(ActivityEvent::BlockerAdded, $card, $actor, ['blocker' => $blocker->key]);
        });
    }

    /**
     * Follows finished and deleted cards too, because they can come back.
     */
    private function refuseCircle(Card $card, Card $blocker): void
    {
        if ($blocker->is($card)) {
            throw new CircularBlockerException($card);
        }

        $seen = [];
        $next = [$blocker->id];

        while ($next !== []) {
            $seen += array_flip($next);
            $rows = DB::table('card_blockers')->whereIntegerInRaw('card_id', $next)->get(['card_id', 'blocker_id']);
            $waiting = $rows->firstWhere('blocker_id', $card->id);

            if ($waiting !== null) {
                throw new CircularBlockerException(Card::withTrashed()->whereKey($waiting->card_id)->sole());
            }

            $next = $rows->pluck('blocker_id')->unique()->reject(fn (int $id): bool => isset($seen[$id]))->values()->all();
        }
    }
}
