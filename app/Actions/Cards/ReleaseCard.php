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

class ReleaseCard
{
    public function __construct(
        private BoardTransaction $board,
        private RecordActivity $recordActivity,
    ) {}

    public function handle(User|Agent $actor, Card $card): void
    {
        $this->board->run(function () use ($actor, $card): void {
            $card = Card::withTrashed()->findOrFail($card->id);
            Gate::forUser($actor)->authorize('release', $card);

            if (! $card->isClaimed()) {
                return;
            }

            $agent = $card->claimant?->name;
            $card->endClaim()->save();

            $this->recordActivity->handle(ActivityEvent::CardReleased, $card, $actor, ['agent' => $agent]);
        });
    }
}
