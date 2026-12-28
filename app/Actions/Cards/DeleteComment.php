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

class DeleteComment
{
    public function __construct(
        private BoardTransaction $board,
        private RecordActivity $recordActivity,
    ) {}

    public function handle(User|Agent $actor, Comment $comment): void
    {
        $this->board->run(function () use ($actor, $comment): void {
            $comment = Comment::query()->findOrFail($comment->id);
            Gate::forUser($actor)->authorize('delete', $comment);

            $comment->delete();

            $this->recordActivity->handle(ActivityEvent::CommentDeleted, $comment->card, $actor, ['comment_id' => $comment->id]);
        });
    }
}
