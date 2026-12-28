<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Actions\Cards\ReleaseCard;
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

#[Name('release_card')]
#[Title('Release a card')]
#[Description('Ends the claim on a card, so another agent can take it. Moving a card to another list ends the claim too.')]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class ReleaseCardTool extends CardChangeTool
{
    public function handle(Request $request, ReleaseCard $releaseCard): Response|ResponseFactory
    {
        return $this->changeCard($request, fn (Agent|User $actor, Card $card) => $releaseCard->handle($actor, $card));
    }
}
