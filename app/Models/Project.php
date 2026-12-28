<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\Color;
use Database\Factories\ProjectFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @property Color $color
 * @property Carbon|null $archived_at
 */
#[Fillable(['name', 'color', 'repo'])]
class Project extends Model
{
    /** @use HasFactory<ProjectFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'color' => Color::class,
            'archived_at' => 'datetime',
        ];
    }

    /**
     * Stored as host/path, so every way of writing the same repo matches and no
     * password in an address is kept.
     *
     * @return Attribute<string|null, string|null>
     */
    protected function repo(): Attribute
    {
        return Attribute::make(set: function (?string $value): ?string {
            $repo = Str::of($value ?? '')
                ->trim()
                ->lower()
                ->replaceMatches('~^[a-z][a-z0-9+.-]*://~', '')
                ->replaceMatches('~[?#].*$~', '')
                ->replaceMatches('~^[^/]*@~', '')
                ->replaceMatches('~^([^/:]+):\d+/~', '$1/')
                ->replaceMatches('~^([^/:]+):/*~', '$1/')
                ->rtrim('/')
                ->chopEnd('.git')
                ->toString();

            return $repo === '' ? null : $repo;
        });
    }

    /**
     * @return HasMany<Card, $this>
     */
    public function cards(): HasMany
    {
        return $this->hasMany(Card::class);
    }

    /**
     * @param  Builder<$this>  $query
     */
    #[Scope]
    protected function visibleTo(Builder $query, User $user): void
    {
        $user->projectAccess()->restrict($query, 'projects.id');
    }

    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }
}
