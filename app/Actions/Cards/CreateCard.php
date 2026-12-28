<?php

declare(strict_types=1);

namespace App\Actions\Cards;

use App\Actions\Activity\RecordActivity;
use App\Actions\Board\BoardTransaction;
use App\Enums\ActivityEvent;
use App\Enums\LandingReason;
use App\Models\Agent;
use App\Models\BoardList;
use App\Models\Card;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

class CreateCard
{
    public function __construct(
        private BoardTransaction $board,
        private CardPositions $positions,
        private RecordActivity $recordActivity,
        private AnnounceLandedCard $announceLanded,
    ) {}

    public function handle(User|Agent $actor, BoardList $list, string $title, ?string $description = null, ?Project $project = null): Card
    {
        return $this->board->run(function () use ($actor, $list, $title, $description, $project): Card {
            $project = $project?->fresh();
            Gate::forUser($actor)->authorize('create', [Card::class, $project]);

            $list = BoardList::query()->findOrFail($list->id);

            $card = new Card(['title' => $title, 'description' => $description]);
            $card->position = $this->positions->bottom($list);
            $card->list()->associate($list);
            $card->project()->associate($project);
            $card->save();

            $this->recordActivity->handle(ActivityEvent::CardCreated, $card, $actor, ['list' => $list->name]);
            $this->announceLanded->handle($card, $list, LandingReason::Created, $actor);

            return $card;
        });
    }
}
