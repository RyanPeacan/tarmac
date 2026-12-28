<?php

declare(strict_types=1);

namespace App\Actions\Cards;

use App\Actions\Activity\RecordActivity;
use App\Actions\Board\BoardTransaction;
use App\Enums\ActivityEvent;
use App\Models\Agent;
use App\Models\Card;
use App\Models\Comment;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

class AddComment
{
    public function __construct(
        private BoardTransaction $board,
        private RecordActivity $recordActivity,
        private AnnounceComment $announceComment,
    ) {}

    public function handle(User|Agent $actor, Card $card, string $body): Comment
    {
        return $this->board->run(function () use ($actor, $card, $body): Comment {
            $card = Card::withTrashed()->findOrFail($card->id);
            Gate::forUser($actor)->authorize('comment', $card);

            $comment = new Comment(['body' => $body]);
            $comment->card()->associate($card);
            $comment->author()->associate($actor);
            $comment->via = $actor->via();
            $comment->save();

            $this->recordActivity->handle(ActivityEvent::CommentAdded, $card, $actor, ['comment_id' => $comment->id]);
            $this->announceComment->handle($comment, $card, $actor);

            return $comment;
        });
    }
}
