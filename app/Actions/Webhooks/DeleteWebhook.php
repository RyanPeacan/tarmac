<?php

declare(strict_types=1);

namespace App\Actions\Webhooks;

use App\Actions\Activity\RecordActivity;
use App\Enums\ActivityEvent;
use App\Models\User;
use App\Models\Webhook;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class DeleteWebhook
{
    public function __construct(private RecordActivity $recordActivity) {}

    /**
     * Its deliveries go with it, also those still waiting to be sent.
     */
    public function handle(User $actor, Webhook $webhook): void
    {
        DB::transaction(function () use ($actor, $webhook): void {
            $webhook = Webhook::query()->lockForUpdate()->findOrFail($webhook->id);
            Gate::forUser($actor)->authorize('delete', $webhook);

            $webhook->delete();

            $this->recordActivity->handle(ActivityEvent::WebhookDeleted, $webhook, $actor);
        });
    }
}
