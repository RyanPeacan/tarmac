<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Actions\Cards\AddBlocker;
use App\Exceptions\CircularBlockerException;
use App\Models\Agent;
use App\Models\Card;
use App\Models\User;
use DomainException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('add_blocker')]
#[Title('Add a blocker')]
#[Description('Makes a card wait for another card. It stays blocked until that card is in a finished list, archived or deleted, and next_card skips it until then.')]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class AddBlockerTool extends CardChangeTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            ...parent::schema($schema),
            'blocker' => $schema->string()->description('The key of the card that has to be finished first.')->required(),
        ];
    }

    public function handle(Request $request, AddBlocker $addBlocker): Response|ResponseFactory
    {
        return $this->changeCard($request, function (Agent|User $actor, Card $card) use ($request, $addBlocker): void {
            $blocker = $this->lookup->card($request->get('blocker'), 'blocker');

            if ($blocker->trashed()) {
                throw new DomainException("{$blocker->key} is in the trash, so no card can wait for it. Bring it back with restore_card first.");
            }

            try {
                $addBlocker->handle($actor, $card, $blocker);
            } catch (CircularBlockerException $circle) {
                throw new DomainException($this->explainCircle($actor, $card, $blocker, $circle->inTheWay));
            }
        }, fn (Card $card): array => $this->answers->blockers($card));
    }

    private function explainCircle(Agent|User $actor, Card $card, Card $blocker, Card $inTheWay): string
    {
        if ($blocker->is($card)) {
            return "{$card->key} can't wait for itself.";
        }

        $name = Gate::forUser($actor)->allows('view', $inTheWay) ? $inTheWay->key : 'A card you can\'t see';

        return "{$name} already waits for {$card->key}, so {$card->key} can't wait for {$blocker->key}: neither could ever start.";
    }
}
