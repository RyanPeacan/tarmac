<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Actions\Cards\CreateCard;
use App\Actions\Cards\SetCardLabels;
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
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('create_card')]
#[Title('Create a card')]
#[Description('Adds a card to the bottom of a list. Look for an existing card first, with "search" in list_cards.')]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class CreateCardTool extends ChangeTool
{
    public function __construct(Caller $caller, private Lookup $lookup, private CardAnswers $answers)
    {
        parent::__construct($caller);
    }

    public function schema(JsonSchema $schema): array
    {
        $project = $schema->union(['string', 'integer'])->description('The name or ID of the project it belongs to.');

        return [
            'title' => $schema->string()->description('What needs doing, at most 255 characters.')->required(),
            'list' => $schema->union(['string', 'integer'])->description('The name or ID of the list to add it to.')->required(),
            'description' => $schema->string()->description('The details, in Markdown.'),
            'project' => $this->caller->projectAccess()->isLimited() ? $project->required() : $project,
            'labels' => $schema->array()->items($schema->union(['string', 'integer']))->description('The names or IDs of its labels. A new name creates a label.'),
            ...parent::schema($schema),
            'request_id' => $this->requestIdSchema($schema),
        ];
    }

    public function handle(Request $request, HandleOnce $handleOnce, CreateCard $createCard, SetCardLabels $setLabels): Response|ResponseFactory
    {
        return $this->attempt($request, function (Agent|User $actor) use ($request, $handleOnce, $createCard, $setLabels): array {
            $request->merge(['title' => is_string($request->get('title')) ? trim($request->get('title')) : $request->get('title')]);
            $this->ignoreBlanks($request, 'labels');
            $request->validate([
                'title' => ['required', 'string', 'max:255'],
                'description' => ['nullable', 'string', 'max:100000'],
                'labels' => ['nullable', 'array', 'max:50'],
            ]);

            $card = $this->once($handleOnce, $request, $actor, function () use ($request, $actor, $createCard, $setLabels): Card {
                $card = $createCard->handle(
                    $actor,
                    $this->lookup->list($request->get('list')),
                    $request->get('title'),
                    $request->get('description') === '' ? null : $request->get('description'),
                    $this->lookup->projectForCard($request->get('project')),
                );
                $setLabels->handle($actor, $card, $this->lookup->labelNames($request->get('labels') ?? []));

                return $card;
            });

            return ['card' => $this->answers->summary($this->lookup->card($card->key))];
        });
    }
}
