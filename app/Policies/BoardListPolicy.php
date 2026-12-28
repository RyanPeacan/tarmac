<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\BoardList;
use App\Models\User;

class BoardListPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->isActive();
    }

    public function view(User $actor, BoardList $list): bool
    {
        return $actor->isActive();
    }

    public function create(User $actor): bool
    {
        return $actor->isAdmin();
    }

    public function update(User $actor, BoardList $list): bool
    {
        return $actor->isAdmin();
    }

    public function reorder(User $actor): bool
    {
        return $actor->isAdmin();
    }

    public function delete(User $actor, BoardList $list): bool
    {
        return $actor->isAdmin();
    }
}
