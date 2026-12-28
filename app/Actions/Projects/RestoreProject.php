<?php

declare(strict_types=1);

namespace App\Actions\Projects;

use App\Actions\Activity\RecordActivity;
use App\Actions\Board\BoardTransaction;
use App\Enums\ActivityEvent;
use App\Enums\LandingReason;
use App\Events\CardLanded;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

class RestoreProject
{
    public function __construct(
        private BoardTransaction $board,
        private RecordActivity $recordActivity,
    ) {}

    /**
     * Its cards come back to the places they had.
     */
    public function handle(User $actor, Project $project): void
    {
        $this->board->run(function () use ($actor, $project): void {
            $project = Project::query()->findOrFail($project->id);
            Gate::forUser($actor)->authorize('restore', $project);

            $project->forceFill(['archived_at' => null])->save();

            $this->recordActivity->handle(ActivityEvent::ProjectRestored, $project, $actor);

            foreach ($project->cards()->onBoard()->with('list')->ordered()->get() as $card) {
                CardLanded::dispatch($card, $card->list, LandingReason::Restored, $actor);
            }
        });
    }
}
