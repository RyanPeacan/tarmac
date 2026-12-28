<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Card;
use App\Models\Project;
use App\Models\User;

class CardPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->isActive();
    }

    public function view(User $actor, Card $card): bool
    {
        return $actor->projectAccess()->allows($card->project_id);
    }

    /**
     * Also decides whether an existing card can be put in the project.
     */
    public function create(User $actor, ?Project $project = null): bool
    {
        return $actor->projectAccess()->allows($project?->id) && ! $project?->isArchived();
    }

    public function update(User $actor, Card $card): bool
    {
        return $this->view($actor, $card) && $card->isOnBoard();
    }

    public function move(User $actor, Card $card): bool
    {
        return $this->update($actor, $card);
    }

    public function archive(User $actor, Card $card): bool
    {
        return $this->update($actor, $card);
    }

    public function restore(User $actor, Card $card): bool
    {
        return $this->view($actor, $card)
            && ($card->trashed() || $card->archived_at !== null)
            && ! $card->project?->isArchived();
    }

    public function delete(User $actor, Card $card): bool
    {
        return $this->view($actor, $card) && ! $card->trashed();
    }

    public function forceDelete(User $actor, Card $card): bool
    {
        return $actor->isAdmin() && $card->trashed();
    }
}
