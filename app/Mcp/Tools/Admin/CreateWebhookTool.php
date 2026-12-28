<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Admin;

use App\Actions\Requests\HandleOnce;
use App\Actions\Webhooks\CreateWebhook;
use App\Models\Webhook;
use App\Webhooks\WebhookAddress;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('create_webhook')]
#[Title('Create a webhook')]
#[Description('Adds a webhook that tells another service when a card lands in a list or someone comments. The answer has its secret, which is shown only once. A list also needs its own switch on, which update_list sets.')]
#[IsDestructive(false)]
class CreateWebhookTool extends AdminTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->description('The name, at most 255 characters.')->required(),
            'address' => $schema->string()->description('Where to send the events. It has to start with https://.')->required(),
            'lists' => $schema->array()->items($schema->union(['string', 'integer']))->description('The names or IDs of the lists that trigger it.'),
            'agents' => $schema->array()->items($schema->union(['string', 'integer']))->description('The names or IDs of the agents it wakes. It gets the comments on every card they watch.'),
            'projects' => $schema->array()->items($schema->union(['string', 'integer']))->description('The names or IDs of the only projects it is told about. Leave it out for every project, and cards without one.'),
            'request_id' => $this->requestIdSchema($schema),
        ];
    }

    public function handle(Request $request, HandleOnce $handleOnce, WebhookAddress $webhookAddress, CreateWebhook $createWebhook): Response|ResponseFactory
    {
        return $this->attempt(function () use ($request, $handleOnce, $webhookAddress, $createWebhook): array {
            $request->validate([
                'name' => ['required', 'string', 'max:255'],
                'address' => ['required', 'string'],
                'lists' => ['nullable', 'array'],
                'agents' => ['nullable', 'array'],
                'projects' => ['nullable', 'array', 'min:1'],
            ], ['projects.min' => 'Name at least one project, or leave "projects" out for every project.']);

            $admin = $this->caller->admin();
            $listIds = $this->lookup->listIds($request->get('lists') ?? []);
            $agentIds = $this->lookup->agentIds($request->get('agents') ?? []);
            $projectIds = $request->get('projects') === null ? null : $this->lookup->projectIds($request->get('projects'));

            // The action checks it again, but by then the board is locked, and a slow name server would hold everyone up.
            $webhookAddress->check($request->get('address'));

            $webhook = $this->once($handleOnce, $request, $admin, fn (): Webhook => $createWebhook->handle(
                $admin,
                trim($request->get('name')),
                $request->get('address'),
                $listIds,
                $agentIds,
                $projectIds,
            ));

            return [
                'webhook' => $this->answers->webhook($webhook),
                ...($webhook->wasRecentlyCreated
                    ? ['secret' => $webhook->secret]
                    : ['next_step' => 'This webhook was made by an earlier call, and its secret was only in that answer. If you never got it, delete the webhook and make a new one.']),
            ];
        });
    }
}
