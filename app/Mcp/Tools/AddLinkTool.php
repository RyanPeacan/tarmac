<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Actions\Cards\AddLink;
use App\Actions\Requests\HandleOnce;
use App\Models\Agent;
use App\Models\Card;
use App\Models\CardLink;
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

#[Name('add_link')]
#[Title('Add a link')]
#[Description('Adds the address of a page to a card, such as a pull request or a document. A pull request on GitHub or Bitbucket starts as open, which update_pull_request changes. get_card shows the links it already has.')]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class AddLinkTool extends CardChangeTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            ...parent::schema($schema),
            'url' => $schema->string()->description('The full address, starting with https:// or http://, without a username or password in it.')->required(),
            'title' => $schema->string()->description('The text to show instead of the address, at most 255 characters.'),
            'request_id' => $this->requestIdSchema($schema),
        ];
    }

    public function handle(Request $request, HandleOnce $handleOnce, AddLink $addLink): Response|ResponseFactory
    {
        return $this->changeCard($request, function (Agent|User $actor, Card $card) use ($request, $handleOnce, $addLink): void {
            $request->validate([
                'url' => ['required', 'string', 'max:2000'],
                'title' => ['nullable', 'string', 'max:255'],
            ]);
            $title = trim((string) $request->get('title'));

            $this->once($handleOnce, $request, $actor, fn (): CardLink => $addLink->handle($actor, $card, $request->get('url'), $title === '' ? null : $title));
        }, fn (Card $card): array => ['links' => $this->answers->links($card)]);
    }
}
