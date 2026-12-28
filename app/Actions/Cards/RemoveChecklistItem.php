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

class RemoveChecklistItem
{
    public function __construct(
        private BoardTransaction $board,
        private RecordActivity $recordActivity,
    ) {}

    public function handle(User|Agent $actor, ChecklistItem $item): void
    {
        $this->board->run(function () use ($actor, $item): void {
            $item = ChecklistItem::query()->findOrFail($item->id);
            Gate::forUser($actor)->authorize('update', $item->card);

            $item->delete();

            $this->recordActivity->handle(ActivityEvent::ChecklistItemRemoved, $item->card, $actor, ['item_id' => $item->id]);
        });
    }
}
