<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Agent;
use App\Models\Comment;
use App\Models\User;

class CommentPolicy
{
    public function __construct(private CardPolicy $cards) {}

    public function update(User|Agent $actor, Comment $comment): bool
    {
        return $comment->isBy($actor) && $this->cards->comment($actor, $comment->card);
    }

    public function delete(User|Agent $actor, Comment $comment): bool
    {
        return $this->update($actor, $comment);
    }
}
