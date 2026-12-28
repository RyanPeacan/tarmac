<?php

declare(strict_types=1);

namespace App\Models;

use App\Access\ProjectAccess;
use App\Enums\Color;
use Database\Factories\AgentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * @property Color $color
 */
#[Fillable(['name', 'color', 'description'])]
class Agent extends Model
{
    /** @use HasFactory<AgentFactory> */
    use HasFactory;

    private ?ProjectAccess $access = null;

    private ?string $via = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'color' => Color::class,
        ];
    }

    /**
     * @return Attribute<string, string>
     */
    protected function name(): Attribute
    {
        return Attribute::make(set: fn (string $value): string => Str::squish($value));
    }

    /**
     * An agent has no access of its own. It borrows that of the token it acts through,
     * and sees nothing until this is called. Reading the agent again drops the access.
     *
     * @param  string|null  $via  The token's name, to show with what the agent does.
     */
    public function actingWith(ProjectAccess $access, ?string $via = null): static
    {
        $this->access = $access;
        $this->via = $via;

        return $this;
    }

    public function projectAccess(): ProjectAccess
    {
        return $this->access ?? ProjectAccess::only([]);
    }

    public function via(): ?string
    {
        return $this->via;
    }

    /**
     * Ignores case and extra spaces. Compared here because MySQL and SQLite disagree
     * on which names are the same.
     */
    public function isNamed(string $name): bool
    {
        return Str::lower($this->name) === Str::lower(Str::squish($name));
    }

    /**
     * @return BelongsToMany<McpClient, $this>
     */
    public function mcpClients(): BelongsToMany
    {
        return $this->belongsToMany(McpClient::class)->orderBy('mcp_clients.name');
    }

    /**
     * Every card the agent last claimed. Add the claimed() scope for the ones it still holds.
     *
     * @return HasMany<Card, $this>
     */
    public function claimedCards(): HasMany
    {
        return $this->hasMany(Card::class, 'claimed_by');
    }
}
