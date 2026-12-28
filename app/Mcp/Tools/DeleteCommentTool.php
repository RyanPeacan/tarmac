<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Actions\Cards\DeleteComment;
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

#[Name('delete_comment')]
#[Title('Delete a comment')]
#[Description('Deletes a comment you wrote yourself, for good.')]
#[IsDestructive]
#[IsOpenWorld(false)]
class DeleteCommentTool extends CardChangeTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            ...parent::schema($schema),
            'comment' => $schema->integer()->description('The ID of the comment, which get_card shows.')->required(),
        ];
    }

    public function handle(Request $request, DeleteComment $deleteComment): Response|ResponseFactory
    {
        return $this->changeCard($request, fn (Agent|User $actor, Card $card) => $deleteComment->handle(
            $actor,
            $this->lookup->part($card->comments(), $request->get('comment'), 'comment'),
        ));
    }
}
