<?php

declare(strict_types=1);

namespace App\Actions\Cards;

use App\Actions\Activity\RecordActivity;
use App\Actions\Board\BoardTransaction;
use App\Enums\ActivityEvent;
use App\Jobs\DeleteStoredFiles;
use App\Models\Card;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

class DeleteCardForGood
{
    public function __construct(
        private BoardTransaction $board,
        private RecordActivity $recordActivity,
    ) {}

    public function handle(User $actor, Card $card): void
    {
        $this->board->run(function () use ($actor, $card): void {
            $card = Card::withTrashed()->findOrFail($card->id);
            Gate::forUser($actor)->authorize('forceDelete', $card);

            $this->recordActivity->handle(ActivityEvent::CardDeletedForGood, $card, $actor);

            $paths = $card->attachments()->pluck('path')->all();
            DeleteStoredFiles::dispatchIf($paths !== [], $paths);
            $card->forceDelete();
        });
    }
}
