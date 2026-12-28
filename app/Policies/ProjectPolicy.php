<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Agent;
use App\Models\Project;
use App\Models\User;

class ProjectPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->isActive();
    }

    public function view(User|Agent $actor, Project $project): bool
    {
        return $actor->projectAccess()->allows($project->id);
    }

    public function create(User|Agent $actor): bool
    {
        return ! $actor->projectAccess()->isLimited();
    }

    public function update(User|Agent $actor, Project $project): bool
    {
        return $this->view($actor, $project);
    }

    /**
     * The repo decides which links a sync puts here, so with project limits someone could
     * use it to get at the links of a project they can't see.
     */
    public function changeRepo(User|Agent $actor, Project $project): bool
    {
        return $this->view($actor, $project) && ! $actor->projectAccess()->isLimited();
    }

    public function archive(User $actor, Project $project): bool
    {
        return $this->view($actor, $project) && ! $project->isArchived();
    }

    public function restore(User $actor, Project $project): bool
    {
        return $this->view($actor, $project) && $project->isArchived();
    }
}
