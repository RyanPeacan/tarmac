<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\ProjectLinkFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The same project in another app, on one machine.
 *
 * @property int $project_id
 * @property bool $is_placed_by_hand Whether a person chose its project, so a sync leaves it there.
 * @property-read Project $project
 */
#[Fillable(['app', 'machine_id', 'machine', 'app_project_id'])]
class ProjectLink extends Model
{
    /** @use HasFactory<ProjectLinkFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'project_id' => 'integer',
            'is_placed_by_hand' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function label(): string
    {
        return "{$this->machine} · {$this->app}";
    }

    /**
     * What agents and webhooks are told.
     *
     * @return array{app: string, machine_id: string, machine: string, project_id: string}
     */
    public function describe(): array
    {
        return [
            'app' => $this->app,
            'machine_id' => $this->machine_id,
            'machine' => $this->machine,
            'project_id' => $this->app_project_id,
        ];
    }
}
