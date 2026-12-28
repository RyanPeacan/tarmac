<?php

declare(strict_types=1);

namespace App\Actions\Projects;

use App\Actions\Activity\RecordActivity;
use App\Enums\ActivityEvent;
use App\Enums\Color;
use App\Models\Agent;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class UpdateProject
{
    public function __construct(private RecordActivity $recordActivity) {}

    public function handle(User|Agent $actor, Project $project, string $name, Color $color, ?string $repo): Project
    {
        return DB::transaction(function () use ($actor, $project, $name, $color, $repo): Project {
            $project = Project::query()->lockForUpdate()->findOrFail($project->id);
            Gate::forUser($actor)->authorize('update', $project);

            $project->fill(['name' => $name, 'color' => $color, 'repo' => $repo]);

            if ($project->isClean()) {
                return $project;
            }

            if ($project->isDirty('repo')) {
                Gate::forUser($actor)->authorize('changeRepo', $project);
            }

            $previousName = $project->getOriginal('name');
            $changed = implode(', ', array_keys($project->getDirty()));
            $project->save();

            $this->recordActivity->handle(ActivityEvent::ProjectEdited, $project, $actor, [
                'changed' => $changed,
                'previous_name' => $previousName,
            ]);

            return $project;
        });
    }
}
