<?php

declare(strict_types=1);

namespace App\Actions\Cards;

use App\Actions\Activity\RecordActivity;
use App\Actions\Board\BoardTransaction;
use App\Enums\ActivityEvent;
use App\Exceptions\LimitReachedException;
use App\Models\Agent;
use App\Models\Card;
use App\Models\ChecklistItem;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

class AddChecklistItem
{
    public function __construct(
        private BoardTransaction $board,
        private RecordActivity $recordActivity,
    ) {}

    /**
     * @throws LimitReachedException
     */
    public function handle(User|Agent $actor, Card $card, string $text): ChecklistItem
    {
        return $this->board->run(function () use ($actor, $card, $text): ChecklistItem {
            $card = Card::withTrashed()->findOrFail($card->id);
            Gate::forUser($actor)->authorize('update', $card);

            if ($card->checklistItems()->count() >= Card::MOST_PARTS) {
                throw LimitReachedException::card('checklist items');
            }

            $item = $card->checklistItems()->create(['text' => $text]);

            $this->recordActivity->handle(ActivityEvent::ChecklistItemAdded, $card, $actor, ['item_id' => $item->id]);

            return $item;
        });
    }
}
