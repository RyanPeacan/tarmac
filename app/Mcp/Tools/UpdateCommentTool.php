<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Actions\Cards\UpdateComment;
use App\Models\Agent;
use App\Models\Card;
use App\Models\Comment;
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

#[Name('update_comment')]
#[Title('Edit a comment')]
#[Description('Replaces the text of a comment you wrote yourself. To answer someone, use add_comment.')]
#[IsDestructive]
#[IsOpenWorld(false)]
class UpdateCommentTool extends CardChangeTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            ...parent::schema($schema),
            'comment' => $schema->integer()->description('The ID of the comment, which get_card shows.')->required(),
            'text' => $schema->string()->description('The whole new comment, in Markdown.')->required(),
        ];
    }

    public function handle(Request $request, UpdateComment $updateComment): Response|ResponseFactory
    {
        return $this->changeCard($request, function (Agent|User $actor, Card $card) use ($request, $updateComment): Comment {
            $request->validate(['text' => ['required', 'string', 'max:100000']]);

            return $updateComment->handle($actor, $this->lookup->part($card->comments(), $request->get('comment'), 'comment'), $request->get('text'));
        }, fn (Card $card, Comment $comment): array => ['comment' => $this->answers->comment($comment)]);
    }
}
