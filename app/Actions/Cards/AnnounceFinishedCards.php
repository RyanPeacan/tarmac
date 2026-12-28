<?php

declare(strict_types=1);

namespace App\Actions\Cards;

use App\Enums\LandingReason;
use App\Events\CardFinished;
use App\Models\Agent;
use App\Models\Card;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class AnnounceFinishedCards
{
    public function __construct(private AnnounceLandedCard $announceLanded) {}

    /**
     * Also lands the cards that were only waiting for these. Call it inside a
     * BoardTransaction, once, after every change is saved.
     *
     * @param  Collection<int, Card>  $cards  Cards that were unfinished before the change and aren't now.
     */
    public function handle(Collection $cards, User|Agent $actor): void
    {
        foreach ($cards as $card) {
            CardFinished::dispatch($card, $actor);
        }

        foreach ($this->freedBy($cards) as $card) {
            $this->announceLanded->handle($card, $card->list, LandingReason::Unblocked, $actor);
        }
    }

    /**
     * Refuses when announcing these would send more than the actor may decide with a change to a
     * list. Call it before handle().
     *
     * @param  Collection<int, Card>  $cards
     *
     * @throws AuthorizationException
     */
    public function authorize(Collection $cards, User $actor): void
    {
        foreach ($this->freedBy($cards) as $card) {
            if ($card->list->sends_landing_webhooks) {
                Gate::forUser($actor)->authorize('sendMore', $card->list);
            }
        }
    }

    /**
     * @param  Collection<int, Card>  $cards
     * @return Collection<int, Card>
     */
    private function freedBy(Collection $cards): Collection
    {
        $ids = $cards->modelKeys();

        return Card::query()
            ->onBoard()
            ->unblocked()
            ->whereIn('cards.id', DB::table('card_blockers')->select('card_id')->whereIntegerInRaw('blocker_id', $ids))
            ->whereKeyNot($ids)
            ->with(['list', 'project.links'])
            ->ordered()
            ->get();
    }
}
