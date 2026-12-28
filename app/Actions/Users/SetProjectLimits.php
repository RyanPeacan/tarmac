<?php

declare(strict_types=1);

namespace App\Actions\Users;

use App\Actions\Activity\RecordActivity;
use App\Enums\ActivityEvent;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class SetProjectLimits
{
    public function __construct(private RecordActivity $recordActivity) {}

    /**
     * @param  list<int>|null  $projectIds  Null lifts the limits. An empty list hides every card and project.
     */
    public function handle(User $actor, User $user, ?array $projectIds): void
    {
        DB::transaction(function () use ($actor, $user, $projectIds): void {
            $actor->lockWhileSignedIn($user);
            $user = User::query()->lockForUpdate()->findOrFail($user->id);
            Gate::forUser($actor)->authorize('setProjectLimits', $user);

            $changes = $user->limitedProjects()->sync($projectIds ?? []);
            $user->forceFill(['has_project_limits' => $projectIds !== null])->save();

            if (! $user->wasChanged('has_project_limits') && array_filter($changes) === []) {
                return;
            }

            $this->recordActivity->handle(ActivityEvent::UserProjectLimitsChanged, $user, $actor, [
                'projects' => $projectIds === null
                    ? null
                    : Project::query()->whereKey($projectIds)->orderBy('name')->pluck('name')->implode(', '),
            ]);
        });
    }
}
