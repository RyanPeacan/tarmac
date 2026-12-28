<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Actions\Cards\ClaimCard;
use App\Actions\Requests\HandleOnce;
use App\Exceptions\ClaimEndedException;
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

#[Name('claim_card')]
#[Title('Claim a card')]
#[Description('Takes a card for your agent before you work on it. Until the claim ends, other agents can\'t change the card. If the card is already claimed, even under your own name, someone else is working on it, so choose another.')]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class ClaimCardTool extends CardChangeTool
{
    public function shouldRegister(): bool
    {
        return $this->caller->canClaim();
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            ...parent::schema($schema),
            'request_id' => $this->requestIdSchema($schema),
        ];
    }

    public function handle(Request $request, ClaimCard $claimCard, HandleOnce $handleOnce): Response|ResponseFactory
    {
        return $this->changeCard($request, function (Agent|User $actor, Card $card) use ($request, $claimCard, $handleOnce): void {
            $agent = $this->agent($actor);
            $claimed = $this->once($handleOnce, $request, $agent, fn (): Card => $claimCard->handle($agent, $card));

            if ($claimed?->isClaimedBy($agent) !== true) {
                throw new ClaimEndedException($card);
            }
        });
    }
}
