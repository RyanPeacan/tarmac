<?php

declare(strict_types=1);

namespace App\Actions\Cards;

use App\Actions\Activity\RecordActivity;
use App\Actions\Board\BoardTransaction;
use App\Enums\ActivityEvent;
use App\Models\Agent;
use App\Models\Card;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

class WatchCard
{
    public function __construct(
        private BoardTransaction $board,
        private RecordActivity $recordActivity,
    ) {}

    public function handle(User|Agent $actor, Card $card, Agent $watcher): void
    {
        $this->board->run(function () use ($actor, $card, $watcher): void {
            $card = Card::withTrashed()->findOrFail($card->id);
            Gate::forUser($actor)->authorize('watch', [$card, $watcher]);

            if ($card->watchers()->syncWithoutDetaching([$watcher->id])['attached'] !== []) {
                $this->recordActivity->handle(ActivityEvent::WatcherAdded, $card, $actor, ['agent' => $watcher->name]);
            }
        });
    }
}
