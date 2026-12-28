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

class CreateProject
{
    public function __construct(private RecordActivity $recordActivity) {}

    public function handle(User|Agent $actor, string $name, Color $color, ?string $repo = null): Project
    {
        return DB::transaction(function () use ($actor, $name, $color, $repo): Project {
            Gate::forUser($actor)->authorize('create', Project::class);

            $project = Project::create(['name' => $name, 'color' => $color, 'repo' => $repo]);

            $this->recordActivity->handle(ActivityEvent::ProjectCreated, $project, $actor);

            return $project;
        });
    }
}
