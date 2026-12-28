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

class UpdateWebhook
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
     * @param  bool|null  $includesText  Null leaves it as it is.
     * @param  bool  $isAddressChecked  Whether WebhookAddress::check() just accepted it. For a caller that already
     *                                  holds the board's lock, because a slow name server would hold everyone up.
     * @return Webhook With a new secret when wasChanged('address'). Show that to the admin once.
     *
     * @throws InvalidWebhookAddressException
     */
    public function handle(User $actor, Webhook $webhook, string $name, #[SensitiveParameter] string $address, array $listIds, array $agentIds, ?array $projectIds, ?bool $includesText = null, bool $isAddressChecked = false): Webhook
    {
        Gate::forUser($actor)->authorize('update', $webhook);

        if (! $isAddressChecked && $address !== $webhook->address) {
            $this->webhookAddress->check($address);
        }

        return $this->board->run(function () use ($actor, $webhook, $name, $address, $listIds, $agentIds, $projectIds, $includesText): Webhook {
            $actor->lockWhileSignedIn();
            $webhook = Webhook::query()->findOrFail($webhook->id);
            $previousName = $webhook->name;

            if (($includesText ?? $webhook->includes_text) !== $webhook->includes_text) {
                Gate::forUser($actor)->authorize('includeText', Webhook::class);
            }

            $webhook->fill(['name' => $name, 'has_project_limits' => $projectIds !== null, 'includes_text' => $includesText ?? $webhook->includes_text]);

            // After APP_KEY is replaced, setting even the same address counts as a change.
            if ($webhook->address !== $address) {
                $webhook->fill(['address' => $address])->forceFill(['failures' => 0])->replaceSecret();
            }

            $webhook->save();
            $changes = [
                ...array_filter($webhook->lists()->sync($listIds)),
                ...array_filter($webhook->agents()->sync($agentIds)),
                ...array_filter($webhook->limitedProjects()->sync($projectIds ?? [])),
            ];

            if ($webhook->wasChanged(['address', 'has_project_limits']) || $changes !== []) {
                Gate::forUser($actor)->authorize('retarget', $webhook);
            }

            if ($webhook->wasChanged() || $changes !== []) {
                $this->recordActivity->handle(ActivityEvent::WebhookEdited, $webhook, $actor, [
                    ...$webhook->describeForActivity(),
                    'previous_name' => $previousName,
                    'address_changed' => $webhook->wasChanged('address'),
                ]);
            }

            return $webhook;
        });
    }
}
