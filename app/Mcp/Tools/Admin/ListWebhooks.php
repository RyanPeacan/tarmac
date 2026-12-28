<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Admin;

use App\Mcp\AdminAnswers;
use App\Models\Webhook;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list_webhooks')]
#[Title('List webhooks')]
#[Description('Lists the webhooks by name, with what triggers them and how their last delivery went. Shows the host of each address, never the whole address.')]
#[IsReadOnly]
#[IsOpenWorld(false)]
class ListWebhooks extends AdminTool
{
    public function handle(): ResponseFactory
    {
        Gate::forUser($this->caller->admin())->authorize('viewAny', Webhook::class);

        return Response::structured([
            'webhooks' => Webhook::query()->with(AdminAnswers::WEBHOOK_RELATIONS)->orderBy('name')->orderBy('id')->get()->map($this->answers->webhook(...))->all(),
        ]);
    }
}
