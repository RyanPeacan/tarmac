<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Actions\Cards\MoveCard;
use App\Enums\CardPlace;
use App\Models\Agent;
use App\Models\Card;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('move_card')]
#[Title('Move a card')]
#[Description('Moves a card to another list, or to another place in its list. It goes to the bottom unless you give one of "place", "before" or "after". Moving it to another list ends the claim on it.')]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class MoveCardTool extends CardChangeTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            ...parent::schema($schema),
            'list' => $schema->union(['string', 'integer'])->description('The name or ID of the list to move it to. Leave it out to stay in the same list, or to use the list of the card in "before" or "after".'),
            'place' => $schema->string()->enum([CardPlace::Top->value, CardPlace::Bottom->value])->description('Where to put it in the list.'),
            'before' => $schema->string()->description('The key of the card to put it right above.'),
            'after' => $schema->string()->description('The key of the card to put it right below.'),
        ];
    }

    public function handle(Request $request, MoveCard $moveCard): Response|ResponseFactory
    {
        return $this->changeCard($request, function (Agent|User $actor, Card $card) use ($request, $moveCard): void {
            $this->ignoreBlanks($request, 'list', 'place', 'before', 'after');
            $request->validate(['place' => ['nullable', Rule::in([CardPlace::Top->value, CardPlace::Bottom->value])]]);
            $given = array_values(array_filter(['place', 'before', 'after'], fn (string $argument): bool => $request->get($argument) !== null));

            if (count($given) > 1) {
                throw ValidationException::withMessages(['place' => 'Give only one of "place", "before" and "after".']);
            }

            if ($given === [] && $request->get('list') === null) {
                throw ValidationException::withMessages(['list' => 'Say where to move the card, with "list", "place", "before" or "after".']);
            }

            $argument = $given[0] ?? 'place';
            $anchor = $argument === 'place' ? null : $this->lookup->card($request->get($argument), $argument);

            $moveCard->handle(
                $actor,
                $card,
                $request->get('list') === null ? ($anchor ?? $card)->list : $this->lookup->list($request->get('list')),
                $anchor === null ? CardPlace::from($request->get('place') ?? CardPlace::Bottom->value) : CardPlace::from($argument),
                $anchor,
            );
        });
    }
}
