<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Admin;

use App\Actions\Lists\ReorderLists;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('reorder_lists')]
#[Title('Reorder the lists')]
#[Description('Puts the lists of the board in a new order, from left to right. Name every list.')]
#[IsDestructive]
#[IsOpenWorld(false)]
class ReorderListsTool extends AdminTool
{
    public function schema(JsonSchema $schema): array
    {
        return ['lists' => $schema->array()->items($schema->union(['string', 'integer']))->description('The name or ID of every list, in the new order.')->required()];
    }

    public function handle(Request $request, ReorderLists $reorderLists): Response|ResponseFactory
    {
        return $this->attempt(function () use ($request, $reorderLists): array {
            $request->validate(['lists' => ['required', 'array']]);
            $reorderLists->handle($this->caller->admin(), $this->lookup->listIds($request->get('lists')));

            return ['lists' => $this->answers->lists()];
        });
    }
}
