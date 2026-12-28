<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Admin;

use App\Actions\Webhooks\SendTest;
use App\Enums\WebhookEvent;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('send_test_webhook')]
#[Title('Send a test')]
#[Description('Sends a test event to a webhook, also while it is paused. list_deliveries shows the result after a few seconds.')]
#[IsDestructive(false)]
class SendTestWebhookTool extends AdminTool
{
    public function schema(JsonSchema $schema): array
    {
        return ['webhook' => $schema->union(['string', 'integer'])->description('The name or ID of the webhook.')->required()];
    }

    public function handle(Request $request, SendTest $sendTest): Response|ResponseFactory
    {
        return $this->attempt(function () use ($request, $sendTest): array {
            $webhook = $this->lookup->webhook($request->get('webhook'));
            $sendTest->handle($this->caller->admin(), $webhook);

            return ['delivery' => $this->answers->delivery($webhook->deliveries()->where('event_type', WebhookEvent::Test)->latest('id')->firstOrFail())];
        });
    }
}
