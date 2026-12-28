<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\Color;
use Database\Factories\BoardListFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property Color $color
 * @property int $position
 * @property bool $is_finished
 * @property bool $sends_landing_webhooks
 * @property bool $sends_comment_webhooks
 * @property int|null $resend_minutes How often a card is sent again until an agent claims it. Null means never.
 */
#[Table('lists')]
#[Fillable(['name', 'color', 'is_finished', 'sends_landing_webhooks', 'sends_comment_webhooks', 'resend_minutes', 'position'])]
class BoardList extends Model
{
    /** @use HasFactory<BoardListFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'color' => Color::class,
            'position' => 'integer',
            'is_finished' => 'boolean',
            'sends_landing_webhooks' => 'boolean',
            'sends_comment_webhooks' => 'boolean',
            'resend_minutes' => 'integer',
        ];
    }

    /**
     * @return HasMany<Card, $this>
     */
    public function cards(): HasMany
    {
        return $this->hasMany(Card::class, 'list_id');
    }

    /**
     * The webhooks its cards can go to, as long as the switch for the event is on.
     *
     * @return BelongsToMany<Webhook, $this>
     */
    public function webhooks(): BelongsToMany
    {
        return $this->belongsToMany(Webhook::class, 'list_webhook', 'list_id', 'webhook_id');
    }

    /**
     * The top card that is free to start on.
     */
    public function nextCard(User|Agent|McpClient|ConnectedApp $viewer, ?Project $project = null): ?Card
    {
        return $this->cards()
            ->onBoard()
            ->visibleTo($viewer)
            ->when($project, fn (Builder $cards, Project $project) => $cards->where('cards.project_id', $project->id))
            ->unclaimed()
            ->unblocked()
            ->ordered()
            ->first();
    }

    /**
     * @param  Builder<$this>  $query
     */
    #[Scope]
    protected function ordered(Builder $query): void
    {
        $query->orderBy('position')->orderBy('id');
    }

    /**
     * @param  Builder<$this>  $query
     */
    #[Scope]
    protected function resending(Builder $query): void
    {
        $query->where('sends_landing_webhooks', true)->whereNotNull('resend_minutes');
    }
}
