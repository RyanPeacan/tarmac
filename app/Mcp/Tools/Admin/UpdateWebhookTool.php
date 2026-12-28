<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Admin;

use App\Actions\Board\BoardTransaction;
use App\Actions\Webhooks\UpdateWebhook;
use App\Models\Webhook;
use App\Webhooks\WebhookAddress;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('update_webhook')]
#[Title('Edit a webhook')]
#[Description('Changes a webhook. What you leave out stays as it is. A new address makes a new secret, which the answer shows only once, and the old one stops working. Of a webhook that includes card text, only the name can be changed here.')]
#[IsDestructive]
class UpdateWebhookTool extends AdminTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'webhook' => $schema->union(['string', 'integer'])->description('The name or ID of the webhook.')->required(),
            'name' => $schema->string()->description('The new name, at most 255 characters.'),
            'address' => $schema->string()->description('The new address. It has to start with https://.'),
            'lists' => $schema->array()->items($schema->union(['string', 'integer']))->description('The names or IDs of all the lists that trigger it. An empty list means none.'),
            'agents' => $schema->array()->items($schema->union(['string', 'integer']))->description('The names or IDs of all the agents it wakes. An empty list means none.'),
            'projects' => $schema->array()->items($schema->union(['string', 'integer']))->description('The names or IDs of the only projects it is told about.'),
            'all_projects' => $schema->boolean()->description('Give true to tell it about every project, and cards without one, instead of "projects".'),
        ];
    }

    public function handle(Request $request, BoardTransaction $board, WebhookAddress $webhookAddress, UpdateWebhook $updateWebhook): Response|ResponseFactory
    {
        return $this->attempt(function () use ($request, $board, $webhookAddress, $updateWebhook): array {
            $this->ignoreBlanks($request, 'address', 'all_projects');
            $request->validate([
                'name' => ['nullable', 'string', 'max:255'],
                'address' => ['nullable', 'string'],
                'lists' => ['nullable', 'array'],
                'agents' => ['nullable', 'array'],
                'projects' => ['nullable', 'array', 'min:1', 'prohibited_if_accepted:all_projects'],
                'all_projects' => ['nullable', 'boolean'],
            ], [
                'projects.min' => 'Name at least one project, or give "all_projects" for every project.',
                'projects.prohibited_if_accepted' => 'Give "projects" or "all_projects", not both.',
            ]);

            if (Arr::whereNotNull(Arr::only($request->all(), ['name', 'address', 'lists', 'agents', 'projects', 'all_projects'])) === []) {
                throw ValidationException::withMessages(['webhook' => 'Give at least one thing to change.']);
            }

            if ($request->get('name') !== null && blank($request->get('name'))) {
                throw ValidationException::withMessages(['name' => 'A webhook needs a name.']);
            }

            if ($request->get('address') !== null) {
                $webhookAddress->check($request->get('address'));
            }

            try {
                $webhook = $board->run(function () use ($request, $updateWebhook): Webhook {
                    $webhook = $this->lookup->webhook($request->get('webhook'));

                    return $updateWebhook->handle(
                        $this->caller->admin(),
                        $webhook,
                        trim($request->get('name') ?? $webhook->name),
                        $request->get('address') ?? $webhook->address,
                        $request->get('lists') === null ? $this->ids($webhook->lists()) : $this->lookup->listIds($request->get('lists')),
                        $request->get('agents') === null ? $this->ids($webhook->agents()) : $this->lookup->agentIds($request->get('agents')),
                        $this->projectIds($request, $webhook),
                        isAddressChecked: true,
                    );
                });
            } catch (DecryptException) {
                throw ValidationException::withMessages(['webhook' => 'This webhook\'s address can\'t be read any more. Delete it and make a new one.']);
            }

            return [
                'webhook' => $this->answers->webhook($webhook),
                ...match (true) {
                    $webhook->wasChanged('address') => ['secret' => $webhook->secret],
                    $request->get('address') !== null => ['next_step' => 'It already had this address, so its secret is still the same. If an earlier call set the address and you never got the secret, delete the webhook and make a new one.'],
                    default => [],
                },
            ];
        });
    }

    /**
     * @return list<int>|null
     */
    private function projectIds(Request $request, Webhook $webhook): ?array
    {
        return match (true) {
            $request->boolean('all_projects') => null,
            $request->get('projects') !== null => $this->lookup->projectIds($request->get('projects')),
            default => $webhook->has_project_limits ? $this->ids($webhook->limitedProjects()) : null,
        };
    }

    /**
     * @param  BelongsToMany<covariant Model, Webhook>  $related
     * @return list<int>
     */
    private function ids(BelongsToMany $related): array
    {
        return array_values(array_map(intval(...), $related->allRelatedIds()->all()));
    }
}
