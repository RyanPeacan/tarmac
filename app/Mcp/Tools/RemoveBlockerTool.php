<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Actions\Cards\RemoveBlocker;
use App\Models\Agent;
use App\Models\Card;
use App\Models\User;
use DomainException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('remove_blocker')]
#[Title('Remove a blocker')]
#[Description('Stops a card waiting for another card. A finished blocker no longer counts, so it doesn\'t have to be removed.')]
#[IsDestructive]
#[IsOpenWorld(false)]
class RemoveBlockerTool extends CardChangeTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            ...parent::schema($schema),
            'blocker' => $schema->string()->description('The key of the card it no longer has to wait for.')->required(),
        ];
    }

    public function handle(Request $request, RemoveBlocker $removeBlocker): Response|ResponseFactory
    {
        return $this->changeCard($request, function (Agent|User $actor, Card $card) use ($request, $removeBlocker): void {
            $blocker = $this->lookup->card($request->get('blocker'), 'blocker');

            if (! $card->blockers()->withTrashed()->whereKey($blocker->id)->exists()) {
                throw new DomainException("{$card->key} doesn't wait for {$blocker->key}. get_card shows what it waits for.");
            }

            $removeBlocker->handle($actor, $card, $blocker);
        }, fn (Card $card): array => $this->answers->blockers($card));
    }
}
