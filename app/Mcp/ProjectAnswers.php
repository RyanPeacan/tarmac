<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Models\Card;
use App\Models\Project;
use Illuminate\Database\Eloquent\Collection;

/**
 * Describes projects that the caller of a tool can see.
 */
final readonly class ProjectAnswers
{
    /**
     * @return array<string, mixed>
     */
    public function describe(Project $project): array
    {
        return $this->describeAll(new Collection([$project]))[0];
    }

    /**
     * @param  Collection<int, Project>  $projects
     * @return list<array<string, mixed>>
     */
    public function describeAll(Collection $projects): array
    {
        $projects->load('links');
        $counts = Card::query()
            ->onBoard()
            ->whereIn('project_id', $projects->modelKeys())
            ->toBase()
            ->groupBy('project_id')
            ->selectRaw('project_id, count(*) as cards')
            ->pluck('cards', 'project_id');

        return array_values($projects->map(fn (Project $project): array => [
            'id' => $project->id,
            'name' => $project->name,
            'color' => $project->color->value,
            'repo' => $project->repo,
            'icon' => $project->icon_path !== null,
            'links' => $project->describeLinks(),
            'archived' => $project->isArchived(),
            'cards' => (int) $counts->get($project->id, 0),
        ])->all());
    }
}
