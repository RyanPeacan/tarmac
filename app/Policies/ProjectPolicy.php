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

    public function archive(User $actor, Project $project): bool
    {
        return $this->view($actor, $project) && ! $project->isArchived();
    }

    public function restore(User $actor, Project $project): bool
    {
        return $this->view($actor, $project) && $project->isArchived();
    }
}
