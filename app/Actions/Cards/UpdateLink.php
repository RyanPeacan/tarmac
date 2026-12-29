<?php

declare(strict_types=1);

namespace App\Actions\Cards;

use App\Actions\Activity\RecordActivity;
use App\Actions\Board\BoardTransaction;
use App\Enums\ActivityEvent;
use App\Exceptions\InvalidLinkException;
use App\Models\Agent;
use App\Models\CardLink;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

class UpdateLink
{
    public function __construct(
        private BoardTransaction $board,
        private RecordActivity $recordActivity,
    ) {}

    /**
     * @throws InvalidLinkException
     */
    public function handle(User|Agent $actor, CardLink $link, string $url, ?string $title): CardLink
    {
        return $this->board->run(function () use ($actor, $link, $url, $title): CardLink {
            $link = CardLink::query()->findOrFail($link->id);
            Gate::forUser($actor)->authorize('update', $link->card);

            $link->fill(['url' => $url, 'title' => $title]);

            if ($link->isDirty('url')) {
                $link->pull_request_state = null;
            }

            if ($link->isClean()) {
                return $link;
            }

            $changed = implode(', ', array_keys($link->getDirty()));
            $link->save();
            $this->recordActivity->handle(ActivityEvent::LinkEdited, $link->card, $actor, ['link_id' => $link->id, 'changed' => $changed]);

            return $link;
        });
    }
}
