<?php

declare(strict_types=1);

namespace App\Actions\Projects;

use App\Actions\Activity\RecordActivity;
use App\Actions\Board\BoardTransaction;
use App\Enums\ActivityEvent;
use App\Events\CardFinished;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

class ArchiveProject
{
    public function __construct(
        private BoardTransaction $board,
        private RecordActivity $recordActivity,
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
                ->onBoard()
                ->whereRelation('list', 'is_finished', false)
                ->ordered()
                ->get();

            $project->forceFill(['archived_at' => now()])->save();

            $this->recordActivity->handle(ActivityEvent::ProjectArchived, $project, $actor);

            foreach ($unfinished as $card) {
                CardFinished::dispatch($card, $actor);
            }
        });
    }
}
