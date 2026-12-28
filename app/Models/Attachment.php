<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\FileType;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Str;

/**
 * @property int $card_id
 * @property string $name What the uploader called it. It says nothing about the content.
 * @property FileType $type
 * @property int $size In bytes.
 * @property string $path
 * @property string|null $via
 * @property-read Card $card
 * @property-read User|Agent $uploader
 */
#[Fillable(['name', 'type', 'size', 'path'])]
class Attachment extends Model
{
    public const int LONGEST_NAME = 255;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'card_id' => 'integer',
            'type' => FileType::class,
            'size' => 'integer',
        ];
    }

    /**
     * Leaves out folders and invisible characters, which could disguise the name.
     *
     * @return Attribute<string, string>
     */
    protected function name(): Attribute
    {
        return Attribute::make(set: function (string $value): string {
            $name = Str::afterLast(str_replace('\\', '/', mb_scrub($value, 'UTF-8')), '/');
            $name = Str::squish((string) preg_replace('/\p{C}/u', '', $name));

            return $name === '' ? 'file' : Str::substr($name, 0, self::LONGEST_NAME);
        });
    }

    /**
     * @return BelongsTo<Card, $this>
     */
    public function card(): BelongsTo
    {
        return $this->belongsTo(Card::class)->withTrashed();
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function uploader(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @param  Builder<$this>  $query
     */
    #[Scope]
    protected function visibleTo(Builder $query, User|Agent|McpClient|ConnectedApp $viewer): void
    {
        $query->whereIn('attachments.card_id', Card::withTrashed()->visibleTo($viewer)->select('cards.id'));
    }
}
