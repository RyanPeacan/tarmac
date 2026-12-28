<?php

declare(strict_types=1);

namespace App\Actions\Projects;

use App\Actions\Activity\RecordActivity;
use App\Actions\Board\BoardTransaction;
use App\Actions\Cards\AnnounceFinishedCards;
use App\Enums\ActivityEvent;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

class ArchiveProject
{
    public function __construct(
        private BoardTransaction $board,
        private RecordActivity $recordActivity,
        private AnnounceFinishedCards $announceFinished,
    ) {}

    /**
     * Hides the project's cards from the board as well, until it is restored.
     */
    public function handle(User $actor, Project $project): void
    {
        $this->board->run(function () use ($actor, $project): void {
            $project = Project::query()->findOrFail($project->id);
            Gate::forUser($actor)->authorize('archive', $project);

            $unfinished = $project->cards()
                ->unfinished()
                ->ordered()
                ->get();

            $project->cards()->whereNotNull('claimed_by')->update(['claimed_by' => null, 'claim_active_at' => null]);
            $project->forceFill(['archived_at' => now()])->save();

            $this->recordActivity->handle(ActivityEvent::ProjectArchived, $project, $actor);

            $this->announceFinished->handle($unfinished, $actor);
        });
    }
}
