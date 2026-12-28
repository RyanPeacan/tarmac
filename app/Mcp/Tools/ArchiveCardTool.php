<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Actions\Cards\ArchiveCard;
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

#[Name('archive_card')]
#[Title('Archive a card')]
#[Description('Hides a card from the board. Use it for work that is no longer needed. restore_card brings it back.')]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class ArchiveCardTool extends CardChangeTool
{
    public function handle(Request $request, ArchiveCard $archiveCard): Response|ResponseFactory
    {
        return $this->changeCard($request, fn (Agent|User $actor, Card $card) => $archiveCard->handle($actor, $card));
    }
}
