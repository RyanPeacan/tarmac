<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Actions\Cards\SetPullRequestState;
use App\Enums\PullRequestState;
use App\Models\Agent;
use App\Models\Card;
use App\Models\CardLink;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('update_pull_request')]
#[Title('Update a pull request')]
#[Description('Marks a pull request on a card as open, merged or closed. Tarmac doesn\'t look this up itself, so it shows what you say here. It changes nothing on GitHub or Bitbucket.')]
#[IsDestructive]
#[IsOpenWorld(false)]
class UpdatePullRequestTool extends CardChangeTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            ...parent::schema($schema),
            'link' => $schema->integer()->description('The ID of the link to the pull request, which get_card shows.')->required(),
            'state' => $schema->string()->enum(PullRequestState::class)->description('Use "closed" for one that was closed without merging.')->required(),
        ];
    }

    public function handle(Request $request, SetPullRequestState $setState): Response|ResponseFactory
    {
        return $this->changeCard($request, function (Agent|User $actor, Card $card) use ($request, $setState): CardLink {
            $request->validate(
                ['state' => ['required', Rule::enum(PullRequestState::class)]],
                ['state' => 'Give the state of the pull request: open, merged or closed.'],
            );

            return $setState->handle(
                $actor,
                $this->lookup->part($card->links(), $request->get('link'), 'link'),
                PullRequestState::from($request->get('state')),
            );
        }, fn (Card $card): array => ['links' => $this->answers->links($card)]);
    }
}
