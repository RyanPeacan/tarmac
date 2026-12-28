<?php

declare(strict_types=1);

namespace App\Actions\Webhooks;

use App\Actions\Board\BoardTransaction;
use App\Enums\WebhookEvent;
use App\Models\User;
use App\Models\Webhook;
use Illuminate\Support\Facades\Gate;

class SendTest
{
    public function __construct(
        private BoardTransaction $board,
        private RecordDeliveries $recordDeliveries,
    ) {}

    /**
     * Also works while the webhook is paused, to check a repair before resuming it.
     */
    public function handle(User $actor, Webhook $webhook): void
    {
        $this->board->run(function () use ($actor, $webhook): void {
            $webhook = Webhook::query()->findOrFail($webhook->id);
            Gate::forUser($actor)->authorize('update', $webhook);

            $this->recordDeliveries->handle(WebhookEvent::Test, [
                'webhook' => $webhook->only(['id', 'name']),
                'actor' => ['type' => 'person', 'name' => $actor->name],
            ], collect([$webhook]));
        });
    }
}
