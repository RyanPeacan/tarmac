<?php

declare(strict_types=1);

namespace App\Actions\Projects;

use App\Actions\Activity\RecordActivity;
use App\Actions\Board\BoardTransaction;
use App\Enums\ActivityEvent;
use App\Enums\Color;
use App\Enums\SyncSkipReason;
use App\Exceptions\InvalidRepoException;
use App\Models\Agent;
use App\Models\Project;
use App\Models\ProjectLink;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * @phpstan-type AppProject array{app: string, machine_id: string, machine: string, project_id: string, title: string, repo?: string|null}
 */
class SyncProjects
{
    public function __construct(
        private BoardTransaction $board,
        private RecordActivity $recordActivity,
        private CreateProject $createProject,
        private UpdateProject $updateProject,
    ) {}

    /**
     * Links projects in other apps to the projects here, and creates the ones that are missing.
     * It never renames, archives, restores or deletes a project, and never removes a link.
     *
     * @param  list<AppProject>  $appProjects
     * @return array{created: list<Project>, changed: list<Project>, unchanged: int, skipped: list<array{project: AppProject, reason: SyncSkipReason}>}
     */
    public function handle(User|Agent $actor, array $appProjects): array
    {
        return $this->board->run(function () use ($actor, $appProjects): array {
            Gate::forUser($actor)->authorize('create', Project::class);

            [$groups, $skipped] = $this->group($appProjects);
            $created = $changed = $unchanged = [];

            // A whole group goes to one project, or the outcome would depend on the order of the list.
            foreach ($groups as ['repo' => $repo, 'projects' => $group]) {
                $links = array_map($this->findLink(...), $group);
                $project = $this->findProject($repo, new Collection(array_filter($links)));

                if ($project?->isArchived()) {
                    array_push($skipped, ...array_map(fn (array $appProject): array => ['project' => $appProject, 'reason' => SyncSkipReason::Archived], $group));

                    continue;
                }

                if ($project === null) {
                    $project = $this->createProject->handle($actor, trim($group[0]['title']), $this->nextColor(), $repo);
                    $created[$project->id] = $project;
                } elseif ($project->repo === null && $repo !== null) {
                    $project = $this->updateProject->handle($actor, $project, $project->name, $project->color, $repo);
                    $changed[$project->id] = $project;
                }

                foreach ($group as $index => $appProject) {
                    $link = $links[$index];
                    $target = $link?->is_placed_by_hand && $link->project->isNot($project) ? $link->project : $project;

                    if ($target->isArchived()) {
                        $skipped[] = ['project' => $appProject, 'reason' => SyncSkipReason::Archived];
                    } elseif ($this->saveLink($actor, $target, $link, $appProject)) {
                        $changed[$target->id] = $target;
                    } else {
                        $unchanged[$target->id] = $target;
                    }
                }
            }

            return [
                'created' => array_values($created),
                'changed' => array_values(array_diff_key($changed, $created)),
                'unchanged' => count(array_diff_key($unchanged, $changed)),
                'skipped' => $skipped,
            ];
        });
    }

    /**
     * Puts projects with the same repo together, and leaves out what can't or mustn't be synced.
     *
     * @param  list<AppProject>  $appProjects
     * @return array{array<string, array{repo: string|null, projects: non-empty-list<AppProject>}>, list<array{project: AppProject, reason: SyncSkipReason}>}
     */
    private function group(array $appProjects): array
    {
        $groups = [];
        $skipped = [];
        $seen = [];

        foreach ($appProjects as $appProject) {
            $identity = Str::lower("{$appProject['app']} {$appProject['machine_id']} {$appProject['project_id']}");
            $repo = null;

            try {
                $repo = (new Project(['repo' => $appProject['repo'] ?? null]))->repo;
                $reason = match (true) {
                    $this->isIgnored($appProject['title'], $repo) => SyncSkipReason::Ignored,
                    isset($seen[$identity]) => SyncSkipReason::Duplicate,
                    default => null,
                };
            } catch (InvalidRepoException) {
                $reason = SyncSkipReason::InvalidRepo;
            }

            if ($reason !== null) {
                $skipped[] = ['project' => $appProject, 'reason' => $reason];

                continue;
            }

            $seen[$identity] = true;
            $key = $repo ?? $identity;
            $groups[$key] = ['repo' => $repo, 'projects' => [...$groups[$key]['projects'] ?? [], $appProject]];
        }

        return [$groups, $skipped];
    }

    private function isIgnored(string $title, ?string $repo): bool
    {
        $name = Str::lower(Str::squish($title));

        foreach (config()->array('tarmac.sync_ignore') as $entry) {
            $entry = Str::lower(Str::squish($entry));

            try {
                $repoEntry = (string) (new Project(['repo' => $entry]))->repo;
            } catch (InvalidRepoException) {
                $repoEntry = $entry;
            }

            if (Str::is($entry, $name) || ($repo !== null && Str::is($repoEntry, $repo))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  AppProject  $appProject
     */
    private function findLink(array $appProject): ?ProjectLink
    {
        return ProjectLink::query()
            ->with('project')
            ->where('app', $appProject['app'])
            ->where('machine_id', $appProject['machine_id'])
            ->where('app_project_id', $appProject['project_id'])
            ->first();
    }

    /**
     * An archived project only counts when no active one fits.
     *
     * @param  Collection<int, ProjectLink>  $links
     */
    private function findProject(?string $repo, Collection $links): ?Project
    {
        $withRepo = $repo === null ? [] : Project::query()->where('repo', $repo)->get()->all();
        $linked = $links->map(fn (ProjectLink $link): Project => $link->project)->all();

        return new Collection([...$withRepo, ...$linked])
            ->sortBy(fn (Project $project): array => [
                $project->isArchived(),
                $repo === null || $project->repo !== $repo,
                $project->repo !== null,
                $project->id,
            ])
            ->first();
    }

    private function nextColor(): Color
    {
        $colors = Color::cases();

        return $colors[Project::query()->count() % count($colors)];
    }

    /**
     * @param  AppProject  $appProject
     */
    private function saveLink(User|Agent $actor, Project $project, ?ProjectLink $link, array $appProject): bool
    {
        $machine = trim($appProject['machine']);

        if ($link === null) {
            $link = new ProjectLink([
                'app' => $appProject['app'],
                'machine_id' => $appProject['machine_id'],
                'machine' => $machine,
                'app_project_id' => $appProject['project_id'],
            ]);
            $link->project()->associate($project);
            $link->save();
            $this->recordActivity->handle(ActivityEvent::ProjectLinkAdded, $project, $actor, ['link' => $link->label()]);

            return true;
        }

        $before = $link->project;
        $previousLabel = $link->label();
        $link->machine = $machine;
        $link->project()->associate($project);

        if ($link->isClean()) {
            return false;
        }

        $isMoved = $link->isDirty('project_id');
        $link->save();

        $this->recordActivity->handle(
            $isMoved ? ActivityEvent::ProjectLinkMoved : ActivityEvent::ProjectLinkEdited,
            $project,
            $actor,
            ['link' => $link->label(), 'from' => $isMoved ? $before->name : $previousLabel],
        );

        return true;
    }
}
