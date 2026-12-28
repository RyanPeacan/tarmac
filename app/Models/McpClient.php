<?php

declare(strict_types=1);

namespace App\Models;

use App\Access\ProjectAccess;
use App\Enums\TokenLifetime;
use App\Models\Concerns\HasOneToken;
use Illuminate\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * What people call a token: the agents it speaks for and what they can reach. Its
 * secret is in Sanctum's table, so replacing the secret keeps everything else.
 *
 * @property bool $is_read_only
 * @property bool $has_project_limits
 */
#[Fillable(['name', 'is_read_only', 'has_project_limits'])]
class McpClient extends Model implements AuthenticatableContract
{
    use Authenticatable, HasOneToken;

    protected $attributes = [
        'is_read_only' => false,
        'has_project_limits' => false,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_read_only' => 'boolean',
            'has_project_limits' => 'boolean',
        ];
    }

    /**
     * @return BelongsToMany<Agent, $this>
     */
    public function agents(): BelongsToMany
    {
        return $this->belongsToMany(Agent::class)->orderBy('agents.name');
    }

    /**
     * The projects this token is limited to. Use projectAccess() to check what it can see.
     *
     * @return BelongsToMany<Project, $this>
     */
    public function limitedProjects(): BelongsToMany
    {
        return $this->belongsToMany(Project::class)->orderBy('projects.name');
    }

    public function projectAccess(): ProjectAccess
    {
        return $this->has_project_limits
            ? ProjectAccess::only($this->limitedProjects()->pluck('projects.id')->all())
            : ProjectAccess::everything();
    }

    /**
     * Makes a new secret, and stops the old one at once, with the file addresses it asked for.
     *
     * @return string The secret, which can't be read again. Show it to the admin once.
     */
    public function issueSecret(TokenLifetime $lifetime): string
    {
        FileAddress::query()->whereMorphedTo('client', $this)->delete();

        return $this->replaceToken($lifetime->expiresAt());
    }

    /**
     * @return array{agents: string, projects: string|null, access: string}
     */
    public function describeForActivity(): array
    {
        return [
            'agents' => $this->agents()->pluck('name')->implode(', '),
            'projects' => $this->has_project_limits ? $this->limitedProjects()->pluck('name')->implode(', ') : null,
            'access' => $this->accessLabel(),
        ];
    }

    public function accessLabel(): string
    {
        return $this->is_read_only ? 'Read-only' : 'Full access';
    }
}
