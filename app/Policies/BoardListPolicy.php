<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\BoardList;
use App\Models\User;
use Illuminate\Auth\Access\Response;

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
        return $actor->canAdministrate();
    }

    public function update(User $actor, BoardList $list): bool
    {
        return $actor->canAdministrate();
    }

    /**
     * Whether a change can make webhooks send more about the cards in this list.
     */
    public function sendMore(User $actor, BoardList $list): Response
    {
        return $actor->isAdmin() || $list->webhooks()->where('includes_text', true)->doesntExist()
            ? Response::allow()
            : Response::deny("A webhook for the list \"{$list->name}\" includes card text, so this can only be done on the website.");
    }

    public function reorder(User $actor): bool
    {
        return $actor->canAdministrate();
    }

    public function delete(User $actor, BoardList $list): bool
    {
        return $actor->canAdministrate();
    }
}
