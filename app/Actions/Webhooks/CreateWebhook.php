<?php

declare(strict_types=1);

namespace App\Actions\Webhooks;

use App\Actions\Activity\RecordActivity;
use App\Actions\Board\BoardTransaction;
use App\Enums\ActivityEvent;
use App\Exceptions\InvalidWebhookAddressException;
use App\Models\User;
use App\Models\Webhook;
use App\Webhooks\WebhookAddress;
use Illuminate\Support\Facades\Gate;
use SensitiveParameter;

class CreateWebhook
{
    public function __construct(
        private BoardTransaction $board,
        private WebhookAddress $webhookAddress,
        private RecordActivity $recordActivity,
    ) {}

    /**
     * @param  list<int>  $listIds
     * @param  list<int>  $agentIds
     * @param  list<int>|null  $projectIds  Null means every project, and cards without one.
     * @return Webhook With its new secret. Show that to the admin once.
     *
     * @throws InvalidWebhookAddressException
     */
    public function handle(User $actor, string $name, #[SensitiveParameter] string $address, array $listIds, array $agentIds, ?array $projectIds, bool $includesText = false): Webhook
    {
        Gate::forUser($actor)->authorize('create', Webhook::class);

        if ($includesText) {
            Gate::forUser($actor)->authorize('includeText', Webhook::class);
        }

        $this->webhookAddress->check($address);

        return $this->board->run(function () use ($actor, $name, $address, $listIds, $agentIds, $projectIds, $includesText): Webhook {
            $webhook = new Webhook(['name' => $name, 'address' => $address, 'has_project_limits' => $projectIds !== null, 'includes_text' => $includesText]);
            $webhook->replaceSecret()->save();
            $webhook->lists()->sync($listIds);
            $webhook->agents()->sync($agentIds);
            $webhook->limitedProjects()->sync($projectIds ?? []);

            $this->recordActivity->handle(ActivityEvent::WebhookCreated, $webhook, $actor, $webhook->describeForActivity());

            return $webhook;
        });
    }
}
