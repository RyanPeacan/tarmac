<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Actions\Cards\UnwatchCard;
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

#[Name('unwatch_card')]
#[Title('Stop watching a card')]
#[Description('Stops waking your agent for comments on the card.')]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class UnwatchCardTool extends CardChangeTool
{
    public function shouldRegister(): bool
    {
        return $this->caller->canActAsAgent();
    }

    public function handle(Request $request, UnwatchCard $unwatchCard): Response|ResponseFactory
    {
        return $this->changeCard($request, function (Agent|User $actor, Card $card) use ($unwatchCard): void {
            $agent = $this->agent($actor);
            $unwatchCard->handle($agent, $card, $agent);
        }, fn (Card $card): array => ['watchers' => $this->answers->watchers($card)]);
    }
}
