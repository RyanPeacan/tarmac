<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\Color;
use App\Enums\FileType;
use App\Exceptions\InvalidRepoException;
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
 * @property string|null $icon_path
 * @property FileType|null $icon_type
 * @property int|null $icon_size In bytes.
 */
#[Fillable(['name', 'color', 'repo'])]
class Project extends Model
{
    /** @use HasFactory<ProjectFactory> */
    use HasFactory;

    public const int ICON_MOST_BYTES = 256 * 1024;

    public const int ICON_MOST_PIXELS = 512;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'color' => Color::class,
            'archived_at' => 'datetime',
            'icon_type' => FileType::class,
            'icon_size' => 'integer',
        ];
    }

    /**
     * Stored as host/path, so every way of writing the same repo matches and no
     * password in an address is kept.
     *
     *
     * @return Attribute<string|null, string|null>
     *
     * @throws InvalidRepoException when set to something that isn't an address
     */
    protected function repo(): Attribute
    {
        return Attribute::make(set: function (?string $value): ?string {
            $address = Str::of($value ?? '')->trim()->lower();

            if ($address->isEmpty()) {
                return null;
            }

            // Only an address with a scheme can have a port. In git@host:123/app, 123 is the owner.
            $port = $address->isMatch('~^[a-z][a-z0-9+.-]*://~') ? '~^([^/:]+):\d+/~' : '~^([^/:]+):/*~';

            $withoutSignIn = $address
                ->replaceMatches('~^[a-z][a-z0-9+.-]*://~', '')
                ->replaceMatches('~^[^/]*@~', '');

            // What comes before another @ could still be part of a password.
            if ($withoutSignIn->contains('@')) {
                throw new InvalidRepoException;
            }

            $repo = $withoutSignIn
                ->replaceMatches('~[?#].*$~s', '')
                ->replaceMatches($port, '$1/')
                ->rtrim('/')
                ->chopEnd('.git')
                ->replaceMatches('~^(?:www|ssh)\.github\.com/~', 'github.com/')
                ->replaceMatches('~^(?:www|altssh)\.gitlab\.com/~', 'gitlab.com/');

            if (! $repo->isMatch('~^[^\s/@:]+(/[^\s/@:]+)+$~D')) {
                throw new InvalidRepoException;
            }

            return $repo->toString();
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
     * The same project in other apps.
     *
     * @return HasMany<ProjectLink, $this>
     */
    public function links(): HasMany
    {
        return $this->hasMany(ProjectLink::class)->orderBy('id');
    }

    /**
     * @return list<array{app: string, machine_id: string, machine: string, project_id: string}>
     */
    public function describeLinks(): array
    {
        return array_values($this->links->map(fn (ProjectLink $link): array => $link->describe())->all());
    }

    /**
     * @param  Builder<$this>  $query
     */
    #[Scope]
    protected function visibleTo(Builder $query, User|McpClient|ConnectedApp $viewer): void
    {
        $viewer->projectAccess()->restrict($query, 'projects.id');
    }

    /**
     * Changes with every new icon, because browsers keep the one they got from an address.
     */
    public function iconUrl(): ?string
    {
        return $this->icon_path === null ? null : route('filament.app.project-icons.show', [
            'project' => $this->id,
            'v' => Str::of($this->icon_path)->afterLast('/')->before('-')->toString(),
        ]);
    }

    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }
}
