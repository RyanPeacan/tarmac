<?php

declare(strict_types=1);

namespace App\Actions\Cards;

use App\Actions\Activity\RecordActivity;
use App\Actions\Board\BoardTransaction;
use App\Enums\ActivityEvent;
use App\Enums\PullRequestState;
use App\Exceptions\NotAPullRequestException;
use App\Models\Agent;
use App\Models\CardLink;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

class SetPullRequestState
{
    public function __construct(
        private BoardTransaction $board,
        private RecordActivity $recordActivity,
    ) {}

    /**
     * @throws NotAPullRequestException
     */
    public function handle(User|Agent $actor, CardLink $link, PullRequestState $state): CardLink
    {
        return $this->board->run(function () use ($actor, $link, $state): CardLink {
            $link = CardLink::query()->findOrFail($link->id);
            Gate::forUser($actor)->authorize('update', $link->card);

            $current = $link->pullRequestState() ?? throw new NotAPullRequestException;

            if ($current === $state) {
                return $link;
            }

            $link->forceFill(['pull_request_state' => $state])->save();
            $this->recordActivity->handle(ActivityEvent::LinkEdited, $link->card, $actor, [
                'link_id' => $link->id,
                'changed' => 'pull_request_state',
                'state' => $state->value,
            ]);

            return $link;
        });
    }
}
