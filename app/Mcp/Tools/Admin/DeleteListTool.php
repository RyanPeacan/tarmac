<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Admin;

use App\Actions\Lists\DeleteList;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('delete_list')]
#[Title('Delete a list')]
#[Description('Deletes a list. If it has cards, also archived or deleted ones, say which list they move to. Agents working on them lose their claims.')]
#[IsDestructive]
#[IsOpenWorld(false)]
class DeleteListTool extends AdminTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'list' => $schema->union(['string', 'integer'])->description('The name or ID of the list to delete.')->required(),
            'move_cards_to' => $schema->union(['string', 'integer'])->description('The name or ID of the list its cards move to.'),
        ];
    }

    public function handle(Request $request, DeleteList $deleteList): Response|ResponseFactory
    {
        return $this->attempt(function () use ($request, $deleteList): array {
            $this->ignoreBlanks($request, 'move_cards_to');
            $list = $this->lookup->list($request->get('list'));
            $destination = $request->get('move_cards_to') === null ? null : $this->lookup->list($request->get('move_cards_to'), 'move_cards_to');

            $deleteList->handle($this->caller->admin(), $list, $destination);

            return ['deleted' => $list->only(['id', 'name']), 'lists' => $this->answers->lists()];
        });
    }
}
