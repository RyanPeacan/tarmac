<?php

declare(strict_types=1);

namespace App\Actions\Cards;

use App\Actions\Activity\RecordActivity;
use App\Actions\Board\BoardTransaction;
use App\Enums\ActivityEvent;
use App\Enums\Color;
use App\Exceptions\LimitReachedException;
use App\Models\Agent;
use App\Models\Card;
use App\Models\Label;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

class SetCardLabels
{
    public function __construct(
        private BoardTransaction $board,
        private RecordActivity $recordActivity,
    ) {}

    /**
     * @param  list<string>  $names  Every label the card should have. One that doesn't exist yet is created, and blank names are ignored.
     *
     * @throws LimitReachedException
     */
    public function handle(User|Agent $actor, Card $card, array $names): void
    {
        $this->board->run(function () use ($actor, $card, $names): void {
            $card = Card::withTrashed()->findOrFail($card->id);
            Gate::forUser($actor)->authorize('update', $card);

            $labels = Label::allByName();
            $ids = [];

            foreach ($names as $name) {
                $key = Label::normalize($name);

                if ($key === '') {
                    continue;
                }

                $label = $labels->get($key) ?? $this->create($actor, $name, $labels->count());
                $labels->put($key, $label);
                $ids[] = $label->id;
            }

            $changes = $card->labels()->sync($ids);

            if ($changes['attached'] === [] && $changes['detached'] === []) {
                return;
            }

            $this->recordActivity->handle(ActivityEvent::CardLabelsChanged, $card, $actor, [
                'added' => $this->names($changes['attached']),
                'removed' => $this->names($changes['detached']),
            ]);
        });
    }

    private function create(User|Agent $actor, string $name, int $existing): Label
    {
        if ($existing >= Label::MOST) {
            throw LimitReachedException::labels();
        }

        $label = Label::create(['name' => $name, 'color' => Color::Gray]);

        $this->recordActivity->handle(ActivityEvent::LabelCreated, $label, $actor);

        return $label;
    }

    /**
     * @param  array<int>  $ids
     */
    private function names(array $ids): string
    {
        return Label::query()->whereKey($ids)->orderBy('name')->pluck('name')->implode(', ');
    }
}
