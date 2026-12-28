<?php

declare(strict_types=1);

namespace App\Actions\Lists;

use App\Actions\Activity\RecordActivity;
use App\Actions\Board\BoardTransaction;
use App\Actions\Cards\AnnounceFinishedCards;
use App\Enums\ActivityEvent;
use App\Enums\Color;
use App\Models\BoardList;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

class UpdateList
{
    public function __construct(
        private BoardTransaction $board,
        private RecordActivity $recordActivity,
        private AnnounceFinishedCards $announceFinished,
    ) {}

    public function handle(User $actor, BoardList $list, string $name, Color $color, bool $isFinished): BoardList
    {
        return $this->board->run(function () use ($actor, $list, $name, $color, $isFinished): BoardList {
            $list = BoardList::query()->findOrFail($list->id);
            Gate::forUser($actor)->authorize('update', $list);

            $list->fill(['name' => $name, 'color' => $color, 'is_finished' => $isFinished]);

            if ($list->isClean()) {
                return $list;
            }

            $previousName = $list->getOriginal('name');
            $changed = implode(', ', array_keys($list->getDirty()));
            $list->save();

            $this->recordActivity->handle(ActivityEvent::ListEdited, $list, $actor, [
                'changed' => $changed,
                'previous_name' => $previousName,
            ]);

            if ($list->wasChanged('is_finished') && $list->is_finished) {
                $this->announceFinished->handle($list->cards()->onBoard()->ordered()->get(), $actor);
            }

            return $list;
        });
    }
}
