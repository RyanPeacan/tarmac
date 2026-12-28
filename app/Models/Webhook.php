<?php

declare(strict_types=1);

namespace App\Models;

use App\Access\ProjectAccess;
use Database\Factories\WebhookFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $address
 * @property string $secret
 * @property bool $has_project_limits
 */
#[Fillable(['name', 'address', 'has_project_limits'])]
#[Hidden(['address', 'secret'])]
class Webhook extends Model
{
    /** @use HasFactory<WebhookFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'address' => 'encrypted',
            'secret' => 'encrypted',
            'has_project_limits' => 'boolean',
        ];
    }

    /**
     * The lists that trigger it, as long as their own switch is on.
     *
     * @return BelongsToMany<BoardList, $this>
     */
    public function lists(): BelongsToMany
    {
        return $this->belongsToMany(BoardList::class, 'list_webhook', 'webhook_id', 'list_id')->orderBy('lists.position');
    }

    /**
     * The agents it wakes.
     *
     * @return BelongsToMany<Agent, $this>
     */
    public function agents(): BelongsToMany
    {
        return $this->belongsToMany(Agent::class)->orderBy('agents.name');
    }

    /**
     * The projects this webhook is limited to. Use projectAccess() to check what it can be told about.
     *
     * @return BelongsToMany<Project, $this>
     */
    public function limitedProjects(): BelongsToMany
    {
        return $this->belongsToMany(Project::class)->orderBy('projects.name');
    }

    /**
     * @return HasMany<WebhookDelivery, $this>
     */
    public function deliveries(): HasMany
    {
        return $this->hasMany(WebhookDelivery::class);
    }

    public function projectAccess(): ProjectAccess
    {
        return $this->has_project_limits
            ? ProjectAccess::only($this->limitedProjects()->pluck('projects.id')->all())
            : ProjectAccess::everything();
    }

    /**
     * Takes effect once the webhook is saved.
     */
    public function replaceSecret(): static
    {
        return $this->forceFill(['secret' => 'whsec_'.base64_encode(random_bytes(32))]);
    }

    /**
     * @return array{lists: string, agents: string, projects: string|null}
     */
    public function describeForActivity(): array
    {
        return [
            'lists' => $this->lists()->pluck('name')->implode(', '),
            'agents' => $this->agents()->pluck('name')->implode(', '),
            'projects' => $this->has_project_limits ? $this->limitedProjects()->pluck('name')->implode(', ') : null,
        ];
    }
}
