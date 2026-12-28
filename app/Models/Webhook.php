<?php

declare(strict_types=1);

namespace App\Models;

use App\Access\ProjectAccess;
use Database\Factories\WebhookFactory;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * @property string $address
 * @property string $secret
 * @property bool $has_project_limits
 * @property bool $includes_text Whether it gets the card's title and the text of comments.
 * @property int $failures How many deliveries in a row failed for good.
 * @property Carbon|null $paused_at
 * @property string|null $pause_reason Null when an admin paused it.
 * @property-read WebhookDelivery|null $latestDelivery
 */
#[Fillable(['name', 'address', 'has_project_limits', 'includes_text'])]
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
            'includes_text' => 'boolean',
            'failures' => 'integer',
            'paused_at' => 'datetime',
        ];
    }

    /**
     * The lists that trigger it, as long as their own switch for the event is on.
     *
     * @return BelongsToMany<BoardList, $this>
     */
    public function lists(): BelongsToMany
    {
        return $this->belongsToMany(BoardList::class, 'list_webhook', 'webhook_id', 'list_id')->orderBy('lists.position');
    }

    /**
     * The agents it wakes. It gets the comments on every card they watch.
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

    /**
     * @return HasOne<WebhookDelivery, $this>
     */
    public function latestDelivery(): HasOne
    {
        return $this->deliveries()->one()->latestOfMany();
    }

    /**
     * @param  Builder<$this>  $query
     */
    #[Scope]
    protected function active(Builder $query): void
    {
        $query->whereNull('paused_at');
    }

    /**
     * The part of the address that is safe to show. The rest often holds a secret.
     */
    public function host(): string
    {
        try {
            return (string) parse_url($this->address, PHP_URL_HOST);
        } catch (DecryptException) {
            return 'Unreadable. Delete it and make a new one.';
        }
    }

    public function isPaused(): bool
    {
        return $this->paused_at !== null;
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
     * @return array{lists: string, agents: string, projects: string|null, includes_text: bool}
     */
    public function describeForActivity(): array
    {
        return [
            'lists' => $this->lists()->pluck('name')->implode(', '),
            'agents' => $this->agents()->pluck('name')->implode(', '),
            'projects' => $this->has_project_limits ? $this->limitedProjects()->pluck('name')->implode(', ') : null,
            'includes_text' => $this->includes_text,
        ];
    }
}
