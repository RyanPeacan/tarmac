<?php

declare(strict_types=1);

namespace App\Actions\Webhooks;

use App\Actions\Board\BoardTransaction;
use App\Enums\LandingReason;
use App\Enums\WebhookEvent;
use App\Models\User;
use App\Models\WebhookDelivery;
use Illuminate\Support\Facades\Gate;

class SendDeliveryAgain
{
    public function __construct(
        private BoardTransaction $board,
        private RecordDeliveries $recordDeliveries,
    ) {}

    /**
     * Sends the same data as a new event. Receivers ignore an id they have seen before.
     */
    public function handle(User $actor, WebhookDelivery $delivery): void
    {
        $this->board->run(function () use ($actor, $delivery): void {
            $delivery = WebhookDelivery::query()->findOrFail($delivery->id);
            Gate::forUser($actor)->authorize('sendAgain', $delivery);

            $data = json_decode($delivery->body, true, flags: JSON_THROW_ON_ERROR)['data'];

            if ($delivery->event_type === WebhookEvent::CardLanded) {
                $data['reason'] = LandingReason::SentAgain;
            }

            $this->recordDeliveries->handle($delivery->event_type, $data, collect([$delivery->webhook]), $delivery->card, $delivery->project_id);
        });
    }
}
