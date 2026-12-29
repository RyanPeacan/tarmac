<?php

declare(strict_types=1);

namespace App\Models;

use App\Actions\Cards\PurgeTrash;
use App\Enums\CardState;
use App\Enums\PullRequestState;
use Database\Factories\CardFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * @property int $list_id
 * @property int|null $project_id
 * @property int $position
 * @property int $version
 * @property Carbon|null $archived_at
 * @property int|null $claimed_by
 * @property Carbon|null $claim_active_at
 * @property string|null $claim_id
 * @property Carbon|null $announced_at When it last landed, or was sent again, in a list that sends webhooks. Null when it wasn't.
 * @property Carbon|null $webhooks_paused_at
 * @property Carbon|null $webhooks_resumed_at
 * @property-read string $key
 * @property-read BoardList $list
 */
#[Fillable(['title', 'description'])]
class Card extends Model
{
    /** @use HasFactory<CardFactory> */
    use HasFactory, SoftDeletes;

    /** Of each kind: checklist items, links, attachments, blockers and cards it blocks. The card page and get_card show them all at once. */
    public const int MOST_PARTS = 200;

    protected $attributes = [
        'version' => 1,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'list_id' => 'integer',
            'project_id' => 'integer',
            'position' => 'integer',
            'version' => 'integer',
            'archived_at' => 'datetime',
            'claimed_by' => 'integer',
            'claim_active_at' => 'datetime',
            'announced_at' => 'datetime',
            'webhooks_paused_at' => 'datetime',
            'webhooks_resumed_at' => 'datetime',
        ];
    }

    /**
     * @return Attribute<non-falsy-string, never>
     */
    protected function key(): Attribute
    {
        return Attribute::get(fn (): string => config()->string('tarmac.card_prefix')."-{$this->id}");
    }

    /**
     * @return BelongsTo<BoardList, $this>
     */
    public function list(): BelongsTo
    {
        return $this->belongsTo(BoardList::class, 'list_id');
    }

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * The agent that last claimed the card. Use isClaimed() to check that the claim still counts.
     *
     * @return BelongsTo<Agent, $this>
     */
    public function claimant(): BelongsTo
    {
        return $this->belongsTo(Agent::class, 'claimed_by');
    }

    /**
     * The agents that are woken when someone else comments.
     *
     * @return BelongsToMany<Agent, $this>
     */
    public function watchers(): BelongsToMany
    {
        return $this->belongsToMany(Agent::class, 'card_watchers')->orderBy('agents.name');
    }

    /**
     * @return HasMany<Comment, $this>
     */
    public function comments(): HasMany
    {
        return $this->hasMany(Comment::class);
    }

    /**
     * @return HasMany<ChecklistItem, $this>
     */
    public function checklistItems(): HasMany
    {
        return $this->hasMany(ChecklistItem::class);
    }

    /**
     * @return HasMany<CardLink, $this>
     */
    public function links(): HasMany
    {
        return $this->hasMany(CardLink::class);
    }

    /**
     * The one state the board shows for all pull requests on the card, or null without any.
     */
    public function pullRequestState(): ?PullRequestState
    {
        $states = $this->links->map(fn (CardLink $link): ?PullRequestState => $link->pullRequestState());

        return array_find(PullRequestState::cases(), fn (PullRequestState $state): bool => $states->containsStrict($state));
    }

    /**
     * @return HasMany<Attachment, $this>
     */
    public function attachments(): HasMany
    {
        return $this->hasMany(Attachment::class);
    }

    /**
     * @return BelongsToMany<Label, $this>
     */
    public function labels(): BelongsToMany
    {
        return $this->belongsToMany(Label::class);
    }

    /**
     * Every card this one waits for or has waited for, including ones the reader may not see.
     *
     * @return BelongsToMany<Card, $this>
     */
    public function blockers(): BelongsToMany
    {
        return $this->belongsToMany(self::class, 'card_blockers', 'card_id', 'blocker_id');
    }

    /**
     * Every card that waits for this one or has waited for it, including ones the reader may not see.
     *
     * @return BelongsToMany<Card, $this>
     */
    public function blocks(): BelongsToMany
    {
        return $this->belongsToMany(self::class, 'card_blockers', 'blocker_id', 'card_id');
    }

    /**
     * @return HasMany<WebhookDelivery, $this>
     */
    public function webhookDeliveries(): HasMany
    {
        return $this->hasMany(WebhookDelivery::class);
    }

    /**
     * @return MorphMany<Activity, $this>
     */
    public function activities(): MorphMany
    {
        return $this->morphMany(Activity::class, 'subject');
    }

    /**
     * @param  Builder<$this>  $query
     */
    #[Scope]
    protected function visibleTo(Builder $query, User|Agent|McpClient|ConnectedApp $viewer): void
    {
        $viewer->projectAccess()->restrict($query, 'cards.project_id');
    }

    /**
     * Leaves out cards that are archived, in the trash or hidden with their project.
     *
     * @param  Builder<$this>  $query
     */
    #[Scope]
    protected function onBoard(Builder $query): void
    {
        $query->whereNull('cards.deleted_at')
            ->whereNull('cards.archived_at')
            ->whereDoesntHave('project', fn (Builder $project) => $project->whereNotNull('archived_at'));
    }

    /**
     * The same rule as isUnfinished().
     *
     * @param  Builder<$this>  $query
     */
    #[Scope]
    protected function unfinished(Builder $query): void
    {
        $query->onBoard()->whereRelation('list', 'is_finished', false);
    }

    /**
     * The same rule as isBlocked().
     *
     * @param  Builder<$this>  $query
     */
    #[Scope]
    protected function unblocked(Builder $query): void
    {
        $query->whereNotIn('cards.id', DB::table('card_blockers')
            ->select('card_id')
            ->whereIn('blocker_id', self::query()->unfinished()->select('cards.id')));
    }

    /**
     * The same rule as isClaimed().
     *
     * @param  Builder<$this>  $query
     */
    #[Scope]
    protected function unclaimed(Builder $query): void
    {
        $query->where(fn (Builder $query) => $query
            ->whereNull('cards.claimed_by')
            ->orWhere('cards.claim_active_at', '<=', self::claimsExpireBefore()));
    }

    /**
     * The same rule as isClaimed().
     *
     * @param  Builder<$this>  $query
     */
    #[Scope]
    protected function claimed(Builder $query): void
    {
        $query->whereNotNull('cards.claimed_by')->where('cards.claim_active_at', '>', self::claimsExpireBefore());
    }

    /**
     * @param  Builder<$this>  $query
     */
    #[Scope]
    protected function ordered(Builder $query): void
    {
        $query->orderBy('cards.position')->orderBy('cards.id');
    }

    /**
     * @param  Builder<$this>  $query
     */
    #[Scope]
    protected function whereCardKey(Builder $query, string $key): void
    {
        $prefix = preg_quote(config()->string('tarmac.card_prefix'), '/');
        $found = preg_match("/^{$prefix}-(\d{1,18})$/iD", trim($key), $matches) === 1;

        $query->whereIn('cards.id', $found ? [(int) $matches[1]] : []);
    }

    /**
     * @param  Builder<$this>  $query
     */
    #[Scope]
    protected function whereTitleOrKey(Builder $query, string $search): void
    {
        $query->where(fn (Builder $either) => $either
            ->whereRaw('instr(lower(cards.title), lower(?)) > 0', [$search])
            ->orWhere(fn (Builder $byKey) => $byKey->whereCardKey($search)));
    }

    public function isOnBoard(): bool
    {
        return ! $this->trashed()
            && $this->archived_at === null
            && ! $this->project?->isArchived();
    }

    public function state(): CardState
    {
        return match (true) {
            $this->project?->isArchived() === true => CardState::ProjectArchived,
            $this->trashed() => CardState::Deleted,
            $this->archived_at !== null => CardState::Archived,
            default => CardState::OnBoard,
        };
    }

    /**
     * How many days are left until PurgeTrash deletes the card for good.
     */
    public function daysLeftInTrash(): int
    {
        return max(0, (int) ceil(now()->diffInDays($this->deleted_at?->addDays(PurgeTrash::DAYS_KEPT))));
    }

    /**
     * Whether other cards still have to wait for this one.
     */
    public function isUnfinished(): bool
    {
        return $this->isOnBoard() && ! $this->list->is_finished;
    }

    public function isBlocked(): bool
    {
        return $this->blockers()->unfinished()->exists();
    }

    public function isClaimed(): bool
    {
        return $this->claimed_by !== null && $this->claim_active_at?->isAfter(self::claimsExpireBefore());
    }

    /**
     * When the claim ends if the agent does nothing more on the card.
     */
    public function claimEndsAt(): ?Carbon
    {
        return $this->isClaimed() ? $this->claim_active_at?->addMinutes(config()->integer('tarmac.claim_minutes')) : null;
    }

    public function isClaimedBy(Agent $agent): bool
    {
        return $this->isClaimed() && $this->claimed_by === $agent->id;
    }

    /**
     * Whether it had as many in 24 hours as one card may, counted from when an admin last resumed them.
     */
    public function hasTooManyDeliveries(): bool
    {
        $since = max(now()->subDay(), $this->webhooks_resumed_at);

        return $this->webhookDeliveries()->where('created_at', '>', $since)->count() >= config()->integer('tarmac.card_webhook_limit');
    }

    /**
     * Takes effect once the card is saved.
     */
    public function endClaim(): static
    {
        return $this->forceFill(['claimed_by' => null, 'claim_active_at' => null, 'claim_id' => null]);
    }

    private static function claimsExpireBefore(): Carbon
    {
        return now()->subMinutes(config()->integer('tarmac.claim_minutes'));
    }
}
