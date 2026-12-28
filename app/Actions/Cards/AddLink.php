<?php

declare(strict_types=1);

namespace App\Actions\Cards;

use App\Actions\Activity\RecordActivity;
use App\Actions\Board\BoardTransaction;
use App\Enums\ActivityEvent;
use App\Exceptions\InvalidLinkException;
use App\Exceptions\LimitReachedException;
use App\Models\Agent;
use App\Models\Card;
use App\Models\CardLink;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

class AddLink
{
    public function __construct(
        private BoardTransaction $board,
        private RecordActivity $recordActivity,
    ) {}

    /**
     * @throws InvalidLinkException
     * @throws LimitReachedException
     */
    public function handle(User|Agent $actor, Card $card, string $url, ?string $title = null): CardLink
    {
        return $this->board->run(function () use ($actor, $card, $url, $title): CardLink {
            $card = Card::withTrashed()->findOrFail($card->id);
            Gate::forUser($actor)->authorize('update', $card);

            if ($card->links()->count() >= Card::MOST_PARTS) {
                throw LimitReachedException::card('links');
            }

            $link = $card->links()->create(['url' => $url, 'title' => $title]);

            $this->recordActivity->handle(ActivityEvent::LinkAdded, $card, $actor, ['link_id' => $link->id]);

            return $link;
        });
    }
}
