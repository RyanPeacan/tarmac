<?php

declare(strict_types=1);

namespace App\Actions\Labels;

use App\Actions\Activity\RecordActivity;
use App\Actions\Board\BoardTransaction;
use App\Enums\ActivityEvent;
use App\Enums\Color;
use App\Exceptions\LabelExistsException;
use App\Models\Label;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

class UpdateLabel
{
    public function __construct(
        private BoardTransaction $board,
        private RecordActivity $recordActivity,
    ) {}

    /**
     * @throws LabelExistsException
     */
    public function handle(User $actor, Label $label, string $name, Color $color): Label
    {
        return $this->board->run(function () use ($actor, $label, $name, $color): Label {
            $label = Label::query()->findOrFail($label->id);
            Gate::forUser($actor)->authorize('update', $label);

            if (Label::named($name)?->is($label) === false) {
                throw new LabelExistsException;
            }

            $label->fill(['name' => $name, 'color' => $color]);

            if ($label->isClean()) {
                return $label;
            }

            $previousName = $label->getOriginal('name');
            $changed = implode(', ', array_keys($label->getDirty()));
            $label->save();

            $this->recordActivity->handle(ActivityEvent::LabelEdited, $label, $actor, [
                'changed' => $changed,
                'previous_name' => $previousName,
            ]);

            return $label;
        });
    }
}
