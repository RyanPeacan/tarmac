<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Actions\Cards\ClaimCard;
use App\Actions\Requests\HandleOnce;
use App\Mcp\Caller;
use App\Mcp\CardAnswers;
use App\Mcp\Lookup;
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

/**
 * Only changes something when it is asked to claim the card, so read-only tokens see it without that option.
 */
#[Name('next_card')]
#[Title('Get the next card')]
#[Description('Finds the top card in a list that is neither blocked nor claimed. A card is blocked until every card it waits for is finished or gone. "card" is null when there is none. Read the rest of it with get_card.')]
class NextCard extends ChangeTool
{
    public function __construct(Caller $caller, private Lookup $lookup, private CardAnswers $answers)
    {
        parent::__construct($caller);
    }

    public function shouldRegister(): bool
    {
        return true;
    }

    public function annotations(): array
    {
        return [
            'readOnlyHint' => ! $this->caller->canActAsAgent(),
            'destructiveHint' => false,
            'openWorldHint' => false,
        ];
    }

    public function schema(JsonSchema $schema): array
    {
        $arguments = [
            'list' => $schema->union(['string', 'integer'])->description('The name or ID of the list to look in.')->required(),
            'project' => $schema->union(['string', 'integer'])->description('The name or ID of a project, to look only at its cards.'),
        ];

        if (! $this->caller->canActAsAgent()) {
            return $arguments;
        }

        return [
            ...$arguments,
            'claim' => $schema->boolean()->description('Whether to claim the card in the same step, so no other agent can take it first.'),
            'agent' => parent::schema($schema)['agent']->required(false)->description('The agent claiming the card.'.($this->caller->mustNameAgent() ? ' Required with "claim".' : '')),
            'request_id' => $this->requestIdSchema($schema),
        ];
    }

    public function handle(Request $request, HandleOnce $handleOnce, ClaimCard $claimCard): Response|ResponseFactory
    {
        $request->validate(['claim' => ['nullable', 'boolean']]);

        if (! $request->boolean('claim')) {
            $card = $this->find($request);

            return Response::structured(['card' => $card === null ? null : $this->answers->summary($card)]);
        }

        return $this->attempt($request, function (Agent|User $actor) use ($request, $handleOnce, $claimCard): array {
            $agent = $this->agent($actor);

            $card = $this->once($handleOnce, $request, $agent, function () use ($request, $agent, $claimCard): ?Card {
                $card = $this->find($request);

                return $card === null ? null : $claimCard->handle($agent, $card);
            }, claims: true);

            return ['card' => $card === null ? null : $this->answers->summary($this->lookup->card($card->key))];
        });
    }

    private function find(Request $request): ?Card
    {
        $project = $request->get('project');

        return $this->lookup->list($request->get('list'))->nextCard(
            $this->caller->client,
            $project === null ? null : $this->lookup->project($project),
        );
    }
}
