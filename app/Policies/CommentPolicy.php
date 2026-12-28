<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Agent;
use App\Models\Comment;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class CommentPolicy
{
    public function __construct(private CardPolicy $cards) {}

    public function update(User|Agent $actor, Comment $comment): Response
    {
        if (! $comment->isBy($actor)) {
            return Response::deny('You can only edit or delete your own comments.');
        }

        return $this->cards->comment($actor, $comment->card) ? Response::allow() : Response::deny();
    }

    public function delete(User|Agent $actor, Comment $comment): Response
    {
        return $this->update($actor, $comment);
    }
}
