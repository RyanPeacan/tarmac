<?php

declare(strict_types=1);

namespace App\Actions\Cards;

use App\Actions\Activity\RecordActivity;
use App\Actions\Board\BoardTransaction;
use App\Enums\ActivityEvent;
use App\Events\CardFinished;
use App\Models\Card;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

class DeleteCard
{
    public function __construct(
        private BoardTransaction $board,
        private RecordActivity $recordActivity,
    ) {}

    /**
     * Puts the card in the trash. PurgeTrash removes it for good after 30 days.
     */
    public function handle(User $actor, Card $card): void
    {
        $this->board->run(function () use ($actor, $card): void {
            $card = Card::withTrashed()->findOrFail($card->id);
            Gate::forUser($actor)->authorize('delete', $card);

            $wasUnfinished = $card->isUnfinished();
            $card->delete();

            $this->recordActivity->handle(ActivityEvent::CardDeleted, $card, $actor);

            if ($wasUnfinished) {
                CardFinished::dispatch($card, $actor);
            }
        });
    }
}
