<?php

declare(strict_types=1);

namespace App\Actions\Cards;

use App\Actions\Activity\RecordActivity;
use App\Actions\Board\BoardTransaction;
use App\Enums\ActivityEvent;
use App\Exceptions\CardClaimedException;
use App\Models\Agent;
use App\Models\Card;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

class ClaimCard
{
    public function __construct(
        private BoardTransaction $board,
        private RecordActivity $recordActivity,
    ) {}

    /**
     * Refuses a card the same agent already holds too: two of its threads can run at once.
     *
     * @throws CardClaimedException
     */
    public function handle(Agent $agent, Card $card): Card
    {
        return $this->board->run(function () use ($agent, $card): Card {
            $card = Card::withTrashed()->findOrFail($card->id);
            Gate::forUser($agent)->authorize('claim', $card);

            if ($card->isClaimed()) {
                throw new CardClaimedException($card);
            }

            $card->forceFill(['claimed_by' => $agent->id, 'claim_active_at' => now(), 'claim_id' => (string) Str::ulid()])->save();

            $this->recordActivity->handle(ActivityEvent::CardClaimed, $card, $agent);

            return $card;
        });
    }
}
