<?php

declare(strict_types=1);

namespace App\Models;

use App\Exceptions\InvalidLinkException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * @property int $card_id
 * @property-read Card $card
 */
#[Fillable(['url', 'title'])]
class CardLink extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'card_id' => 'integer',
        ];
    }

    /**
     * @return Attribute<string, string>
     *
     * @throws InvalidLinkException when set to anything but an http or https address
     */
    protected function url(): Attribute
    {
        return Attribute::make(set: function (string $value): string {
            $url = trim($value);

            return Str::isUrl($url, ['http', 'https']) ? $url : throw new InvalidLinkException;
        });
    }

    /**
     * @return BelongsTo<Card, $this>
     */
    public function card(): BelongsTo
    {
        return $this->belongsTo(Card::class)->withTrashed();
    }
}
