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

class ArchiveCard
{
    public function __construct(
        private BoardTransaction $board,
        private RecordActivity $recordActivity,
    ) {}

    public function handle(User $actor, Card $card): void
    {
        $this->board->run(function () use ($actor, $card): void {
            $card = Card::withTrashed()->findOrFail($card->id);
            Gate::forUser($actor)->authorize('archive', $card);

            $wasUnfinished = $card->isUnfinished();
            $card->forceFill(['archived_at' => now()])->save();

            $this->recordActivity->handle(ActivityEvent::CardArchived, $card, $actor);

            if ($wasUnfinished) {
                CardFinished::dispatch($card, $actor);
            }
        });
    }
}
