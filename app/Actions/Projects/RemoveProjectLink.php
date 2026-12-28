<?php

declare(strict_types=1);

namespace App\Actions\Projects;

use App\Actions\Activity\RecordActivity;
use App\Actions\Board\BoardTransaction;
use App\Enums\ActivityEvent;
use App\Models\ProjectLink;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

class RemoveProjectLink
{
    public function __construct(private BoardTransaction $board, private RecordActivity $recordActivity) {}

    public function handle(User $actor, ProjectLink $link): void
    {
        $this->board->run(function () use ($actor, $link): void {
            $link = ProjectLink::query()->with('project')->findOrFail($link->id);
            Gate::forUser($actor)->authorize('update', $link->project);

            $link->delete();

            $this->recordActivity->handle(ActivityEvent::ProjectLinkRemoved, $link->project, $actor, ['link' => $link->label()]);
        });
    }
}
