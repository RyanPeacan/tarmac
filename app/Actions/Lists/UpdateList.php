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

    /**
     * @param  bool|null  $sendsLandingWebhooks  Null leaves it and $resendMinutes as they are.
     * @param  int|null  $resendMinutes  Null means never.
     * @param  bool|null  $sendsCommentWebhooks  Null leaves it as it is.
     */
    public function handle(User $actor, BoardList $list, string $name, Color $color, bool $isFinished, ?bool $sendsLandingWebhooks = null, ?int $resendMinutes = null, ?bool $sendsCommentWebhooks = null): BoardList
    {
        return $this->board->run(function () use ($actor, $list, $name, $color, $isFinished, $sendsLandingWebhooks, $resendMinutes, $sendsCommentWebhooks): BoardList {
            $list = BoardList::query()->findOrFail($list->id);
            Gate::forUser($actor)->authorize('update', $list);

            $list->fill([
                'name' => $name,
                'color' => $color,
                'is_finished' => $isFinished,
            ]);

            if ($sendsLandingWebhooks !== null) {
                $list->fill(['sends_landing_webhooks' => $sendsLandingWebhooks, 'resend_minutes' => $resendMinutes]);
            }

            if ($sendsCommentWebhooks !== null) {
                $list->sends_comment_webhooks = $sendsCommentWebhooks;
            }

            if ($list->isClean()) {
                return $list;
            }

            if ($list->isDirty(['sends_landing_webhooks', 'resend_minutes', 'sends_comment_webhooks'])) {
                Gate::forUser($actor)->authorize('sendMore', $list);
            }

            $previousName = $list->getOriginal('name');
            $changed = implode(', ', array_keys($list->getDirty()));
            $list->save();

            $this->recordActivity->handle(ActivityEvent::ListEdited, $list, $actor, [
                'changed' => $changed,
                'previous_name' => $previousName,
            ]);

            if ($list->wasChanged('is_finished') && $list->is_finished) {
                $cards = $list->cards()->onBoard()->ordered()->get();
                $this->announceFinished->authorize($cards, $actor);
                $this->announceFinished->handle($cards, $actor);
            }

            return $list;
        });
    }
}
