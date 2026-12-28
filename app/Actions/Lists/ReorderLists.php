<?php

declare(strict_types=1);

namespace App\Actions\Lists;

use App\Actions\Activity\RecordActivity;
use App\Actions\Board\BoardTransaction;
use App\Enums\ActivityEvent;
use App\Exceptions\ListsChangedException;
use App\Models\BoardList;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

class ReorderLists
{
    public function __construct(
        private BoardTransaction $board,
        private RecordActivity $recordActivity,
    ) {}

    /**
     * @param  list<int>  $ids  Every list, in the new order.
     *
     * @throws ListsChangedException
     */
    public function handle(User $actor, array $ids): void
    {
        $this->board->run(function () use ($actor, $ids): void {
            Gate::forUser($actor)->authorize('reorder', BoardList::class);

            $lists = BoardList::query()->ordered()->get()->keyBy('id');
            $current = $lists->modelKeys();

            if (count($ids) !== count($current) || array_diff($current, $ids) !== []) {
                throw new ListsChangedException;
            }

            if ($ids === $current) {
                return;
            }

            foreach ($ids as $index => $id) {
                $lists[$id]->update(['position' => $index + 1]);
            }

            // The change belongs to no single list, so it is recorded on the person.
            $this->recordActivity->handle(ActivityEvent::ListsReordered, $actor, $actor, [
                'order' => implode(', ', array_map(fn (int $id): string => $lists[$id]->name, $ids)),
            ]);
        });
    }
}
