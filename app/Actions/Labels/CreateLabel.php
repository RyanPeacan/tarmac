<?php

declare(strict_types=1);

namespace App\Actions\Labels;

use App\Actions\Activity\RecordActivity;
use App\Actions\Board\BoardTransaction;
use App\Enums\ActivityEvent;
use App\Enums\Color;
use App\Exceptions\LabelExistsException;
use App\Exceptions\LimitReachedException;
use App\Models\Label;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

class CreateLabel
{
    public function __construct(
        private BoardTransaction $board,
        private RecordActivity $recordActivity,
    ) {}

    /**
     * @throws LabelExistsException
     * @throws LimitReachedException
     */
    public function handle(User $actor, string $name, Color $color): Label
    {
        return $this->board->run(function () use ($actor, $name, $color): Label {
            Gate::forUser($actor)->authorize('create', Label::class);

            if (Label::named($name) !== null) {
                throw new LabelExistsException;
            }

            if (Label::query()->count() >= Label::MOST) {
                throw LimitReachedException::labels();
            }

            $label = Label::create(['name' => $name, 'color' => $color]);

            $this->recordActivity->handle(ActivityEvent::LabelCreated, $label, $actor);

            return $label;
        });
    }
}
