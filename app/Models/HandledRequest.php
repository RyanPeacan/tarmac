<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A change an agent asked for with a request ID, so asking again doesn't repeat it.
 *
 * @property int $card_id
 * @property string $key
 * @property string $arguments
 * @property string|null $claim_id
 * @property-read Card $card
 */
#[Fillable(['key', 'arguments', 'card_id', 'claim_id'])]
class HandledRequest extends Model
{
    public const UPDATED_AT = null;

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
     * @return BelongsTo<Card, $this>
     */
    public function card(): BelongsTo
    {
        return $this->belongsTo(Card::class)->withTrashed();
    }
}
