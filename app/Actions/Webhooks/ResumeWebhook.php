<?php

declare(strict_types=1);

namespace App\Actions\Webhooks;

use App\Actions\Activity\RecordActivity;
use App\Actions\Board\BoardTransaction;
use App\Enums\ActivityEvent;
use App\Models\User;
use App\Models\Webhook;
use Illuminate\Support\Facades\Gate;

class ResumeWebhook
{
    public function __construct(
        private BoardTransaction $board,
        private RecordActivity $recordActivity,
    ) {}

    /**
     * Cards that landed while it was paused aren't sent.
     */
    public function handle(User $actor, Webhook $webhook): void
    {
        $this->board->run(function () use ($actor, $webhook): void {
            $webhook = Webhook::query()->findOrFail($webhook->id);
            Gate::forUser($actor)->authorize('update', $webhook);

            if (! $webhook->isPaused()) {
                return;
            }

            $webhook->forceFill(['paused_at' => null, 'pause_reason' => null, 'failures' => 0])->save();

            $this->recordActivity->handle(ActivityEvent::WebhookResumed, $webhook, $actor);
        });
    }
}
