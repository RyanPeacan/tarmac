<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Admin;

use App\Actions\Webhooks\DeleteWebhook;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('delete_webhook')]
#[Title('Delete a webhook')]
#[Description('Deletes a webhook with its deliveries. The ones still waiting are never sent.')]
#[IsDestructive]
#[IsOpenWorld(false)]
class DeleteWebhookTool extends AdminTool
{
    public function schema(JsonSchema $schema): array
    {
        return ['webhook' => $schema->union(['string', 'integer'])->description('The name or ID of the webhook.')->required()];
    }

    public function handle(Request $request, DeleteWebhook $deleteWebhook): Response|ResponseFactory
    {
        return $this->attempt(function () use ($request, $deleteWebhook): array {
            $webhook = $this->lookup->webhook($request->get('webhook'));
            $deleteWebhook->handle($this->caller->admin(), $webhook);

            return ['deleted' => $webhook->only(['id', 'name'])];
        });
    }
}
