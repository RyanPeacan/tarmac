<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Actions\Cards\WatchCard;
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

#[Name('watch_card')]
#[Title('Watch a card')]
#[Description('Wakes your agent when someone else comments on the card, if an admin has set up a webhook for it. You can watch a card that another agent holds. get_card shows who watches a card.')]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class WatchCardTool extends CardChangeTool
{
    public function shouldRegister(): bool
    {
        return $this->caller->canActAsAgent();
    }

    public function handle(Request $request, WatchCard $watchCard): Response|ResponseFactory
    {
        return $this->changeCard($request, function (Agent|User $actor, Card $card) use ($watchCard): void {
            $agent = $this->agent($actor);
            $watchCard->handle($agent, $card, $agent);
        }, fn (Card $card): array => ['watchers' => $this->answers->watchers($card)]);
    }
}
