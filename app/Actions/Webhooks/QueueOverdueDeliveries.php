<?php

declare(strict_types=1);

namespace App\Actions\Webhooks;

use App\Enums\DeliveryStatus;
use App\Jobs\SendWebhook;
use App\Models\WebhookDelivery;
use Illuminate\Database\Eloquent\Builder;

class QueueOverdueDeliveries
{
    private const int MINUTES_LATE = 15;

    /**
     * Queues deliveries again whose job was lost, or never reached the queue. While no
     * worker runs, one gets another job each time it is late. Only the first of them sends.
     */
    public function handle(): void
    {
        $this->overdue()->eachById(function (WebhookDelivery $delivery): void {
            // Before queueing it, so a worker that starts at once isn't overruled.
            if ($this->overdue()->whereKey($delivery->id)->update(['next_attempt_at' => now()]) === 1) {
                SendWebhook::dispatch($delivery);
            }
        });
    }

    /**
     * @return Builder<WebhookDelivery>
     */
    private function overdue(): Builder
    {
        return WebhookDelivery::query()
            ->where('status', DeliveryStatus::Pending)
            ->where('next_attempt_at', '<=', now()->subMinutes(self::MINUTES_LATE));
    }
}
