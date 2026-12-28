<?php

declare(strict_types=1);

namespace App\Models;

use App\Access\ProjectAccess;
use App\Enums\TokenLifetime;
use Illuminate\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Support\Str;
use Laravel\Sanctum\HasApiTokens;
use Laravel\Sanctum\PersonalAccessToken;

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
    /** @use HasApiTokens<PersonalAccessToken> */
    use Authenticatable, HasApiTokens;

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

    /**
     * @return MorphOne<PersonalAccessToken, $this>
     */
    public function token(): MorphOne
    {
        return $this->morphOne(PersonalAccessToken::class, 'tokenable');
    }

    /**
     * @param  Builder<$this>  $query
     */
    #[Scope]
    protected function active(Builder $query): void
    {
        $query->whereRelation('token', 'expires_at', '>', now());
    }

    /**
     * @param  Builder<$this>  $query
     */
    #[Scope]
    protected function expired(Builder $query): void
    {
        $query->whereRelation('token', 'expires_at', '<=', now());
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
        $this->tokens()->delete();
        FileAddress::query()->whereMorphedTo('client', $this)->delete();

        $new = $this->createToken('mcp', expiresAt: $lifetime->expiresAt());
        // Sanctum puts the row's number in front, which would hide the prefix.
        $secret = Str::after($new->plainTextToken, '|');
        $new->accessToken->forceFill(['hint' => substr($secret, -4)])->save();

        return $secret;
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
