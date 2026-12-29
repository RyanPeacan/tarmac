<?php

declare(strict_types=1);

namespace App\Models;

use App\Mcp\Caller;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * An address that lets whoever has it send one file to a card, send an icon for a project, or get one attachment, once.
 *
 * @property int|null $card_id Null when it is for a project's icon.
 * @property int|null $project_id Only set when it is for a project's icon.
 * @property int|null $attachment_id Null when it is for sending a file.
 * @property string|null $name What to call the file that is sent.
 * @property Carbon|null $used_at
 * @property Carbon $expires_at
 * @property-read McpClient|ConnectedApp|null $client
 * @property-read Agent|null $agent
 * @property-read Card|null $card
 * @property-read Project|null $project
 * @property-read Attachment|null $attachment
 */
#[Fillable(['secret_hash', 'name', 'expires_at'])]
class FileAddress extends Model
{
    use MassPrunable;

    public $timestamps = false;

    public const int MINUTES_VALID = 10;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'card_id' => 'integer',
            'project_id' => 'integer',
            'attachment_id' => 'integer',
            'used_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function client(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return BelongsTo<Agent, $this>
     */
    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }

    /**
     * @return BelongsTo<Card, $this>
     */
    public function card(): BelongsTo
    {
        return $this->belongsTo(Card::class)->withTrashed();
    }

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * @return BelongsTo<Attachment, $this>
     */
    public function attachment(): BelongsTo
    {
        return $this->belongsTo(Attachment::class);
    }

    public static function hash(string $secret): string
    {
        return hash('sha256', $secret);
    }

    /**
     * @return Builder<static>
     */
    public static function usable(string $secret): Builder
    {
        return static::query()
            ->where('secret_hash', self::hash($secret))
            ->whereNull('used_at')
            ->where('expires_at', '>', now());
    }

    /**
     * The token or app that asked for the address, with the access it has now. Null once it no longer works.
     */
    public function caller(): ?Caller
    {
        $client = $this->client;

        return $client !== null && $client->newQuery()->whereKey($client->getKey())->active()->exists()
            ? new Caller($client)
            : null;
    }

    /**
     * Who sends a file with it: the agent or person, with the access they have now. Null once they may not.
     */
    public function actor(): Agent|User|null
    {
        try {
            return $this->fresh()?->caller()?->actor($this->agent?->name);
        } catch (AuthorizationException) {
            return null;
        }
    }

    /**
     * Uses the address up. Only one request can.
     */
    public function markUsed(): bool
    {
        return static::query()
            ->whereKey($this->id)
            ->whereNull('used_at')
            ->where('expires_at', '>', now())
            ->update(['used_at' => now()]) === 1;
    }

    /**
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::query()->where('expires_at', '<=', now());
    }
}
