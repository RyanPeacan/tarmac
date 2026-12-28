<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\Color;
use Database\Factories\LabelFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * @property Color $color
 */
#[Fillable(['name', 'color'])]
class Label extends Model
{
    /** @use HasFactory<LabelFactory> */
    use HasFactory;

    public const int MOST = 500;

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
     * @return BelongsToMany<Card, $this>
     */
    public function cards(): BelongsToMany
    {
        return $this->belongsToMany(Card::class);
    }

    /**
     * Ignores case and extra spaces. Compared here because MySQL and SQLite disagree
     * on which names are the same, which is also why the table has no unique index.
     */
    public static function named(string $name): ?self
    {
        return self::allByName()->get(self::normalize($name));
    }

    /**
     * @return Collection<string, self>
     */
    public static function allByName(): Collection
    {
        return self::query()->get()->toBase()->keyBy(fn (self $label): string => self::normalize($label->name));
    }

    public static function normalize(string $name): string
    {
        return Str::lower(Str::squish($name));
    }
}
