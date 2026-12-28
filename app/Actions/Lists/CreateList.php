<?php

declare(strict_types=1);

namespace App\Actions\Lists;

use App\Actions\Activity\RecordActivity;
use App\Actions\Board\BoardTransaction;
use App\Enums\ActivityEvent;
use App\Enums\Color;
use App\Models\BoardList;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

class CreateList
{
    public function __construct(
        private BoardTransaction $board,
        private RecordActivity $recordActivity,
    ) {}

    public function handle(User $actor, string $name, Color $color, bool $isFinished = false, bool $sendsLandingWebhooks = false): BoardList
    {
        return $this->board->run(function () use ($actor, $name, $color, $isFinished, $sendsLandingWebhooks): BoardList {
            Gate::forUser($actor)->authorize('create', BoardList::class);

            $list = BoardList::create([
                'name' => $name,
                'color' => $color,
                'is_finished' => $isFinished,
                'sends_landing_webhooks' => $sendsLandingWebhooks,
                'position' => (int) BoardList::query()->max('position') + 1,
            ]);

            $this->recordActivity->handle(ActivityEvent::ListCreated, $list, $actor);

            return $list;
        });
    }
}
