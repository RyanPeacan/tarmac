<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Actions\Cards\AddChecklistItem;
use App\Actions\Cards\RemoveChecklistItem;
use App\Actions\Cards\UpdateChecklistItem;
use App\Actions\Requests\HandleOnce;
use App\Models\Agent;
use App\Models\Card;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('update_checklist')]
#[Title('Change the checklist')]
#[Description('Adds, edits, ticks and removes items of the checklist on a card, in one step. Items you don\'t name stay as they are.')]
#[IsDestructive]
#[IsOpenWorld(false)]
class UpdateChecklistTool extends CardChangeTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            ...parent::schema($schema),
            'add' => $schema->array()->items($schema->string())->description('The text of each new item, at most 1000 characters. They go at the bottom.'),
            'edit' => $schema->array()->items($schema->object([
                'id' => $schema->integer()->description('The ID of the item, which get_card shows.')->required(),
                'text' => $schema->string()->description('The new text.'),
                'is_done' => $schema->boolean()->description('Whether it is done.'),
            ]))->description('The items to change. Give "text", "is_done" or both.'),
            'remove' => $schema->array()->items($schema->integer())->description('The IDs of the items to take away.'),
            'request_id' => $this->requestIdSchema($schema),
        ];
    }

    public function handle(Request $request, HandleOnce $handleOnce, AddChecklistItem $addItem, UpdateChecklistItem $updateItem, RemoveChecklistItem $removeItem): Response|ResponseFactory
    {
        return $this->changeCard($request, function (Agent|User $actor, Card $card) use ($request, $handleOnce, $addItem, $updateItem, $removeItem): void {
            $this->ignoreBlanks($request, 'add', 'edit', 'remove');
            $request->validate([
                'add' => ['nullable', 'array', 'max:100'],
                'add.*' => ['required', 'string', 'max:1000'],
                'edit' => ['nullable', 'array', 'max:100'],
                'edit.*' => ['array'],
                'edit.*.text' => ['required_without:edit.*.is_done', 'nullable', 'string', 'max:1000'],
                'edit.*.is_done' => ['nullable', 'boolean'],
                'remove' => ['nullable', 'array', 'max:100'],
            ]);
            [$add, $edit, $remove] = array_map(fn (string $argument): array => $request->get($argument) ?? [], ['add', 'edit', 'remove']);

            if ($add === [] && $edit === [] && $remove === []) {
                throw ValidationException::withMessages(['card' => 'Give at least one thing to change: "add", "edit" or "remove".']);
            }

            $change = function () use ($actor, $card, $add, $edit, $remove, $addItem, $updateItem, $removeItem): Card {
                foreach ($edit as $changes) {
                    $item = $this->lookup->part($card->checklistItems(), $changes['id'] ?? null, 'item');
                    $text = isset($changes['text']) ? trim($changes['text']) : $item->text;

                    if ($text === '') {
                        throw ValidationException::withMessages(['edit' => 'An item needs text. To take it away, use "remove".']);
                    }

                    $updateItem->handle($actor, $item, $text, filled($changes['is_done'] ?? null) ? (bool) $changes['is_done'] : $item->is_done);
                }

                foreach ($remove as $id) {
                    $removeItem->handle($actor, $this->lookup->part($card->checklistItems(), $id, 'item'));
                }

                foreach ($add as $text) {
                    $addItem->handle($actor, $card, trim($text));
                }

                return $card;
            };

            $this->once($handleOnce, $request, $actor, $change);
        }, fn (Card $card): array => ['checklist' => $this->answers->checklist($card)]);
    }
}
