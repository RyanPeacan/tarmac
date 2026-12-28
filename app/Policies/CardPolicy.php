<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Agent;
use App\Models\Card;
use App\Models\Project;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class CardPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->isActive();
    }

    public function view(User|Agent $actor, Card $card): bool
    {
        return $actor->projectAccess()->allows($card->project_id);
    }

    public function viewTrash(User $actor): bool
    {
        return $actor->isAdmin();
    }

    /**
     * Also decides whether an existing card can be put in the project.
     */
    public function create(User|Agent $actor, ?Project $project = null): bool
    {
        return $actor->projectAccess()->allows($project?->id) && ! $project?->isArchived();
    }

    /**
     * Covers everything on the card except comments and watchers.
     */
    public function update(User|Agent $actor, Card $card): Response
    {
        return $this->unlessHeldByAnother($actor, $card, $this->comment($actor, $card));
    }

    public function comment(User|Agent $actor, Card $card): bool
    {
        return $this->view($actor, $card) && $card->isOnBoard();
    }

    /**
     * Also decides who can stop the agent from watching.
     */
    public function watch(User|Agent $actor, Card $card, Agent $watcher): bool
    {
        return $this->comment($actor, $card) && ($actor instanceof User || $actor->is($watcher));
    }

    /**
     * Whether someone else already holds the card is for ClaimCard to check.
     */
    public function claim(User|Agent $actor, Card $card): bool
    {
        return $actor instanceof Agent && $this->comment($actor, $card);
    }

    public function release(User|Agent $actor, Card $card): Response
    {
        return $this->update($actor, $card);
    }

    public function move(User|Agent $actor, Card $card): Response
    {
        return $this->update($actor, $card);
    }

    public function archive(User|Agent $actor, Card $card): Response
    {
        return $this->update($actor, $card);
    }

    public function restore(User|Agent $actor, Card $card): bool
    {
        return $this->view($actor, $card)
            && ($card->trashed() || $card->archived_at !== null)
            && ! $card->project?->isArchived();
    }

    public function delete(User|Agent $actor, Card $card): Response
    {
        return $this->unlessHeldByAnother($actor, $card, $this->view($actor, $card) && ! $card->trashed());
    }

    public function resumeWebhooks(User $actor, Card $card): bool
    {
        return $actor->isAdmin();
    }

    public function forceDelete(User $actor, Card $card): bool
    {
        return $actor->isAdmin() && $card->trashed();
    }

    private function unlessHeldByAnother(User|Agent $actor, Card $card, bool $allowed): Response
    {
        if (! $allowed) {
            return Response::deny();
        }

        return $actor instanceof Agent && $card->isClaimed() && ! $card->isClaimedBy($actor)
            ? Response::deny("{$card->key} is claimed by {$card->claimant?->name}.")
            : Response::allow();
    }
}
