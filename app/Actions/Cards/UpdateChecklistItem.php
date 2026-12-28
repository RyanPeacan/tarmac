<?php

declare(strict_types=1);

namespace App\Actions\Cards;

use App\Actions\Activity\RecordActivity;
use App\Actions\Board\BoardTransaction;
use App\Enums\ActivityEvent;
use App\Models\Agent;
use App\Models\ChecklistItem;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

class UpdateChecklistItem
{
    public function __construct(
        private BoardTransaction $board,
        private RecordActivity $recordActivity,
    ) {}

    public function handle(User|Agent $actor, ChecklistItem $item, string $text, bool $isDone): ChecklistItem
    {
        return $this->board->run(function () use ($actor, $item, $text, $isDone): ChecklistItem {
            $item = ChecklistItem::query()->findOrFail($item->id);
            Gate::forUser($actor)->authorize('update', $item->card);

            $item->fill(['text' => $text, 'is_done' => $isDone]);

            if ($item->isClean()) {
                return $item;
            }

            $changed = implode(', ', array_keys($item->getDirty()));
            $item->save();

            $this->recordActivity->handle(ActivityEvent::ChecklistItemEdited, $item->card, $actor, [
                'item_id' => $item->id,
                'is_done' => $isDone,
                'changed' => $changed,
            ]);

            return $item;
        });
    }
}
