<?php

declare(strict_types=1);

namespace App\Actions\Cards;

use App\Actions\Activity\RecordActivity;
use App\Actions\Board\BoardTransaction;
use App\Enums\ActivityEvent;
use App\Models\Agent;
use App\Models\Comment;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

class UpdateComment
{
    public function __construct(
        private BoardTransaction $board,
        private RecordActivity $recordActivity,
    ) {}

    public function handle(User|Agent $actor, Comment $comment, string $body): Comment
    {
        return $this->board->run(function () use ($actor, $comment, $body): Comment {
            $comment = Comment::query()->findOrFail($comment->id);
            Gate::forUser($actor)->authorize('update', $comment);

            $comment->body = $body;

            if ($comment->isClean()) {
                return $comment;
            }

            $comment->via = $actor->via();
            $comment->save();

            $this->recordActivity->handle(ActivityEvent::CommentEdited, $comment->card, $actor, ['comment_id' => $comment->id]);

            return $comment;
        });
    }
}
