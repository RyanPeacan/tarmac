<?php

declare(strict_types=1);

namespace App\Actions\Projects;

use App\Actions\Activity\RecordActivity;
use App\Enums\ActivityEvent;
use App\Jobs\DeleteStoredFiles;
use App\Models\Agent;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class RemoveProjectIcon
{
    public function __construct(private RecordActivity $recordActivity) {}

    public function handle(User|Agent $actor, Project $project): void
    {
        DB::transaction(function () use ($actor, $project): void {
            $project = Project::query()->whereNull('archived_at')->lockForUpdate()->findOrFail($project->id);
            Gate::forUser($actor)->authorize('update', $project);

            if ($project->icon_path === null) {
                return;
            }

            DeleteStoredFiles::dispatch([$project->icon_path]);
            $project->forceFill(['icon_path' => null, 'icon_type' => null, 'icon_size' => null])->save();

            $this->recordActivity->handle(ActivityEvent::ProjectEdited, $project, $actor, [
                'changed' => 'icon',
                'previous_name' => $project->name,
            ]);
        });
    }
}
