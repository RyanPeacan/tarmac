<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Actions\Cards\DeleteCard;
use App\Models\Agent;
use App\Models\Card;
use App\Models\User;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('delete_card')]
#[Title('Delete a card')]
#[Description('Puts a card in the trash, which deletes it for good after 30 days. Until then, restore_card brings it back. To only hide a card, use archive_card.')]
#[IsDestructive(true)]
#[IsOpenWorld(false)]
class DeleteCardTool extends CardChangeTool
{
    public function handle(Request $request, DeleteCard $deleteCard): Response|ResponseFactory
    {
        return $this->changeCard($request, fn (Agent|User $actor, Card $card) => $deleteCard->handle($actor, $card));
    }
}
