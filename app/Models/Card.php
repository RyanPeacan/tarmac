<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\CardFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * @property int $list_id
 * @property int|null $project_id
 * @property int $position
 * @property int $version
 * @property Carbon|null $archived_at
 * @property-read string $key
 * @property-read BoardList $list
 */
#[Fillable(['title', 'description'])]
class Card extends Model
{
    /** @use HasFactory<CardFactory> */
    use HasFactory, SoftDeletes;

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
     * @param  Builder<$this>  $query
     */
    #[Scope]
    protected function visibleTo(Builder $query, User $user): void
    {
        $user->projectAccess()->restrict($query, 'cards.project_id');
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

    public function isOnBoard(): bool
    {
        return ! $this->trashed()
            && $this->archived_at === null
            && ! $this->project?->isArchived();
    }

    /**
     * Whether other cards still have to wait for this one.
     */
    public function isUnfinished(): bool
    {
        return $this->isOnBoard() && ! $this->list->is_finished;
    }
}
