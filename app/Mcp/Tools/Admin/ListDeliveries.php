<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Admin;

use App\Models\WebhookDelivery;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list_deliveries')]
#[Title('List deliveries')]
#[Description('Lists what was sent to a webhook in the last 30 days, newest first, and what it answered.')]
#[IsReadOnly]
#[IsOpenWorld(false)]
class ListDeliveries extends AdminTool
{
    private const int DELIVERIES_PER_PAGE = 25;

    public function schema(JsonSchema $schema): array
    {
        return [
            'webhook' => $schema->union(['string', 'integer'])->description('The name or ID of the webhook.')->required(),
            'page' => $schema->integer()->min(1)->description('The page to show, from "next_page" in the last answer.'),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        Gate::forUser($this->caller->admin())->authorize('viewAny', WebhookDelivery::class);
        $this->ignoreBlanks($request, 'page');
        $request->validate(['page' => ['nullable', 'integer', 'between:1,1000000']]);

        $page = (int) ($request->get('page') ?? 1);
        $deliveries = $this->lookup->webhook($request->get('webhook'))->deliveries();
        $total = $deliveries->count();

        return Response::structured([
            'deliveries' => $deliveries->with('card')->latest('id')->forPage($page, self::DELIVERIES_PER_PAGE)->get()->map($this->answers->delivery(...))->all(),
            'total' => $total,
            'next_page' => $total > $page * self::DELIVERIES_PER_PAGE ? $page + 1 : null,
        ]);
    }
}
