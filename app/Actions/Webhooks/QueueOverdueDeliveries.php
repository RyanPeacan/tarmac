<?php

declare(strict_types=1);

namespace App\Actions\Webhooks;

use App\Enums\DeliveryStatus;
use App\Jobs\SendWebhook;
use App\Models\WebhookDelivery;

class QueueOverdueDeliveries
{
    private const int MINUTES_LATE = 15;

    /**
     * Queues deliveries again whose job was lost, or never reached the queue. One that
     * is only waiting for a busy worker gets a second job, which then does nothing.
     */
    public function handle(): void
    {
        WebhookDelivery::query()
            ->where('status', DeliveryStatus::Pending)
            ->where('next_attempt_at', '<=', now()->subMinutes(self::MINUTES_LATE))
            ->eachById(function (WebhookDelivery $delivery): void {
                SendWebhook::dispatch($delivery);
                $delivery->update(['next_attempt_at' => now()]);
            });
    }
}
