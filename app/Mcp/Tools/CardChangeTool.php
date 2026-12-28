<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Enums\CardState;
use App\Mcp\Caller;
use App\Mcp\CardAnswers;
use App\Mcp\Lookup;
use App\Models\Agent;
use App\Models\Card;
use App\Models\User;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;

/**
 * A tool that changes a card that already exists. It answers with the card as it is afterwards.
 */
abstract class CardChangeTool extends ChangeTool
{
    public function __construct(Caller $caller, protected Lookup $lookup, protected CardAnswers $answers)
    {
        parent::__construct($caller);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'card' => $schema->string()->description('The key of the card, such as '.config()->string('tarmac.card_prefix').'-42.')->required(),
            ...parent::schema($schema),
        ];
    }

    /**
     * @param  Closure(Agent|User, Card): mixed  $change
     */
    protected function changeCard(Request $request, Closure $change): Response|ResponseFactory
    {
        return $this->attempt($request, function (Agent|User $actor) use ($request, $change): array {
            $card = $this->lookup->card($request->get('card'));

            try {
                $change($actor, $card);
            } catch (AuthorizationException $refusal) {
                throw $refusal->response()->message() === null
                    ? new AuthorizationException($this->explainState($this->lookup->card($card->key)))
                    : $refusal;
            }

            return ['card' => $this->answers->summary($this->lookup->card($card->key))];
        });
    }

    private function explainState(Card $card): string
    {
        return match ($card->state()) {
            CardState::ProjectArchived => "{$card->key} belongs to an archived project. Someone has to restore the project on the website first.",
            CardState::Deleted => "{$card->key} is in the trash. Bring it back with restore_card first.",
            CardState::Archived => "{$card->key} is archived. Bring it back with restore_card first.",
            CardState::OnBoard => "{$card->key} is already on the board.",
        };
    }
}
