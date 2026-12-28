<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Actions\Cards\RemoveLink;
use App\Models\Agent;
use App\Models\Card;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('remove_link')]
#[Title('Remove a link')]
#[Description('Takes a link off a card.')]
#[IsDestructive]
#[IsOpenWorld(false)]
class RemoveLinkTool extends CardChangeTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            ...parent::schema($schema),
            'link' => $schema->integer()->description('The ID of the link, which get_card shows.')->required(),
        ];
    }

    public function handle(Request $request, RemoveLink $removeLink): Response|ResponseFactory
    {
        return $this->changeCard(
            $request,
            fn (Agent|User $actor, Card $card) => $removeLink->handle($actor, $this->lookup->part($card->links(), $request->get('link'), 'link')),
            fn (Card $card): array => ['links' => $this->answers->links($card)],
        );
    }
}
