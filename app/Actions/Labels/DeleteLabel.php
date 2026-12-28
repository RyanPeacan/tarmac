<?php

declare(strict_types=1);

namespace App\Actions\Labels;

use App\Actions\Activity\RecordActivity;
use App\Actions\Board\BoardTransaction;
use App\Enums\ActivityEvent;
use App\Models\Label;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class DeleteLabel
{
    public function __construct(
        private BoardTransaction $board,
        private RecordActivity $recordActivity,
    ) {}

    public function handle(User $actor, Label $label): void
    {
        $this->board->run(function () use ($actor, $label): void {
            $label = Label::query()->findOrFail($label->id);
            Gate::forUser($actor)->authorize('delete', $label);

            $count = DB::table('card_label')->where('label_id', $label->id)->count();
            $label->delete();

            $this->recordActivity->handle(ActivityEvent::LabelDeleted, $label, $actor, ['cards' => $count]);
        });
    }
}
