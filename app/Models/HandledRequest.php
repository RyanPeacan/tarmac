<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * A change an agent asked for with a request ID, so asking again doesn't repeat it.
 *
 * @property string $key
 * @property string $arguments
 * @property string|null $claim_id
 * @property-read Card|Comment|CardLink|Project|BoardList|Webhook|null $result
 */
#[Fillable(['key', 'arguments', 'claim_id'])]
class HandledRequest extends Model
{
    public const UPDATED_AT = null;

    /**
     * What the request made or changed. Null once that is gone for good.
     *
     * @return MorphTo<Model, $this>
     */
    public function result(): MorphTo
    {
        return $this->morphTo()->withTrashed();
    }
}
