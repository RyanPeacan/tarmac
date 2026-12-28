<?php

declare(strict_types=1);

namespace App\Actions\Webhooks;

use App\Actions\Board\BoardTransaction;
use App\Enums\DeliveryStatus;
use App\Enums\WebhookEvent;
use App\Models\Webhook;
use App\Models\WebhookDelivery;

class CountOutcome
{
    private const int FAILURES_ALLOWED = 5;

    public function __construct(
        private BoardTransaction $board,
        private PauseWebhook $pauseWebhook,
    ) {}

    /**
     * Pauses a webhook when too many deliveries in a row failed for good. Tests don't count.
     */
    public function handle(WebhookDelivery $delivery): void
    {
        if ($delivery->event_type === WebhookEvent::Test) {
            return;
        }

        if ($delivery->status === DeliveryStatus::Delivered) {
            Webhook::query()->active()->whereKey($delivery->webhook_id)->where('failures', '>', 0)->update(['failures' => 0]);

            return;
        }

        $this->board->run(function () use ($delivery): void {
            $webhook = Webhook::query()->active()->find($delivery->webhook_id);

            if ($webhook === null) {
                return;
            }

            $webhook->increment('failures');

            if ($webhook->failures >= self::FAILURES_ALLOWED) {
                $this->pauseWebhook->handle(null, $webhook, "{$webhook->failures} deliveries in a row failed. The last one: {$delivery->outcome()}");
            }
        });
    }
}
