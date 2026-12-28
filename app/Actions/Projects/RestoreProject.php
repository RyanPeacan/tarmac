<?php

declare(strict_types=1);

namespace App\Actions\Projects;

use App\Actions\Activity\RecordActivity;
use App\Actions\Board\BoardTransaction;
use App\Actions\Cards\AnnounceLandedCard;
use App\Enums\ActivityEvent;
use App\Enums\LandingReason;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

class RestoreProject
{
    public function __construct(
        private BoardTransaction $board,
        private RecordActivity $recordActivity,
        private AnnounceLandedCard $announceLanded,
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

            foreach ($project->cards()->onBoard()->with(['list', 'project.links'])->ordered()->get() as $card) {
                $this->announceLanded->handle($card, $card->list, LandingReason::Restored, $actor);
            }
        });
    }
}
