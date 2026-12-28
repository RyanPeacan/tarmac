<?php

declare(strict_types=1);

namespace App\Actions\Cards;

use App\Actions\Activity\RecordActivity;
use App\Actions\Board\BoardTransaction;
use App\Enums\ActivityEvent;
use App\Models\Agent;
use App\Models\CardLink;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

class RemoveLink
{
    public function __construct(
        private BoardTransaction $board,
        private RecordActivity $recordActivity,
    ) {}

    public function handle(User|Agent $actor, CardLink $link): void
    {
        $this->board->run(function () use ($actor, $link): void {
            $link = CardLink::query()->findOrFail($link->id);
            Gate::forUser($actor)->authorize('update', $link->card);

            $link->delete();

            $this->recordActivity->handle(ActivityEvent::LinkRemoved, $link->card, $actor, [
                'link_id' => $link->id,
                'host' => parse_url($link->url, PHP_URL_HOST),
            ]);
        });
    }
}
