<?php

declare(strict_types=1);

namespace App\Actions\Cards;

use App\Actions\Activity\RecordActivity;
use App\Actions\Board\BoardTransaction;
use App\Enums\ActivityEvent;
use App\Exceptions\StaleCardException;
use App\Models\Agent;
use App\Models\Card;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

class UpdateCard
{
    public function __construct(
        private BoardTransaction $board,
        private RecordActivity $recordActivity,
    ) {}

    /**
     * @param  int  $version  The version of the card the new text is based on.
     *
     * @throws StaleCardException
     */
    public function handle(User|Agent $actor, Card $card, int $version, string $title, ?string $description, ?Project $project): Card
    {
        return $this->board->run(function () use ($actor, $card, $version, $title, $description, $project): Card {
            $card = Card::withTrashed()->findOrFail($card->id);
            Gate::forUser($actor)->authorize('update', $card);

            if ($card->version !== $version) {
                throw new StaleCardException($card);
            }

            $project = $project?->fresh();

            if ($card->project_id !== $project?->id) {
                Gate::forUser($actor)->authorize('create', [Card::class, $project]);
            }

            $card->fill(['title' => $title, 'description' => $description]);
            $card->project()->associate($project);

            if ($card->isClean()) {
                return $card;
            }

            $changed = array_map(
                fn (string $column): string => $column === 'project_id' ? 'project' : $column,
                array_keys($card->getDirty()),
            );

            $card->version++;
            $card->save();

            $this->recordActivity->handle(ActivityEvent::CardEdited, $card, $actor, ['changed' => implode(', ', $changed)]);

            return $card;
        });
    }
}
