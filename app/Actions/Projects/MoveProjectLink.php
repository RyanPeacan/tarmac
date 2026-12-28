<?php

declare(strict_types=1);

namespace App\Actions\Projects;

use App\Actions\Activity\RecordActivity;
use App\Actions\Board\BoardTransaction;
use App\Enums\ActivityEvent;
use App\Models\Project;
use App\Models\ProjectLink;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

class MoveProjectLink
{
    public function __construct(private BoardTransaction $board, private RecordActivity $recordActivity) {}

    /**
     * Later syncs leave the link where it was put.
     */
    public function handle(User $actor, ProjectLink $link, Project $to): void
    {
        $this->board->run(function () use ($actor, $link, $to): void {
            $link = ProjectLink::query()->with('project')->findOrFail($link->id);
            $to = Project::query()->findOrFail($to->id);
            Gate::forUser($actor)->authorize('update', $link->project);
            Gate::forUser($actor)->authorize('update', $to);

            if ($link->project->is($to)) {
                return;
            }

            $from = $link->project->name;
            $link->project()->associate($to);
            $link->is_placed_by_hand = true;
            $link->save();

            $this->recordActivity->handle(ActivityEvent::ProjectLinkMoved, $to, $actor, ['link' => $link->label(), 'from' => $from]);
        });
    }
}
