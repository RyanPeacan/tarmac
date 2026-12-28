<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Actions\Cards\AddComment;
use App\Actions\Requests\HandleOnce;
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

#[Name('add_comment')]
#[Title('Add a comment')]
#[Description('Writes a comment on a card. Use it to report progress, ask a question or answer someone. You can comment on a card that another agent holds.')]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class AddCommentTool extends CardChangeTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            ...parent::schema($schema),
            'text' => $schema->string()->description('The comment, in Markdown.')->required(),
            'request_id' => $this->requestIdSchema($schema),
        ];
    }

    public function handle(Request $request, HandleOnce $handleOnce, AddComment $addComment): Response|ResponseFactory
    {
        return $this->changeCard($request, function (Agent|User $actor, Card $card) use ($request, $handleOnce, $addComment): Comment {
            $request->validate(['text' => ['required', 'string', 'max:100000']]);

            return $this->once($handleOnce, $request, $actor, fn (): Comment => $addComment->handle($actor, $card, $request->get('text')));
        }, fn (Card $card, Comment $comment): array => ['comment' => $this->answers->comment($comment)]);
    }
}
