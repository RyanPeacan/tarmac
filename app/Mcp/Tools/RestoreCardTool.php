<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Actions\Cards\RestoreCard;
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

#[Name('restore_card')]
#[Title('Restore a card')]
#[Description('Brings a card back from the archive or the trash, to the bottom of the list it was in.')]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class RestoreCardTool extends CardChangeTool
{
    public function handle(Request $request, RestoreCard $restoreCard): Response|ResponseFactory
    {
        return $this->changeCard($request, fn (Agent|User $actor, Card $card) => $restoreCard->handle($actor, $card));
    }
}
