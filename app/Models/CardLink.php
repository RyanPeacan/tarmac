<?php

declare(strict_types=1);

namespace App\Models;

use App\Exceptions\InvalidLinkException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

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
     * @throws InvalidLinkException when set to anything but an http or https address, or to one with a sign-in
     */
    protected function url(): Attribute
    {
        return Attribute::make(set: function (string $value): string {
            $url = trim($value);

            $parts = parse_url($url) ?: [];

            $isPage = in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
                && ($parts['host'] ?? '') !== ''
                && ! isset($parts['user'])
                && preg_match('/[\s\p{C}]/u', $url) === 0;

            return $isPage ? $url : throw new InvalidLinkException;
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
