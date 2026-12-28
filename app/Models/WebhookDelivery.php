<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\DeliveryStatus;
use App\Enums\WebhookEvent;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One event for one webhook, however many attempts it takes.
 *
 * @property WebhookEvent $event_type
 * @property int|null $card_id
 * @property int|null $project_id
 * @property DeliveryStatus $status
 * @property int $attempts
 * @property int|null $response_status
 * @property Carbon|null $last_attempt_at
 * @property Carbon|null $next_attempt_at
 * @property Carbon $created_at
 * @property-read Webhook $webhook
 */
#[Fillable(['event_id', 'event_type', 'card_id', 'project_id', 'body', 'attempts', 'status', 'response_status', 'error', 'last_attempt_at', 'next_attempt_at'])]
class WebhookDelivery extends Model
{
    use MassPrunable;

    public const UPDATED_AT = null;

    public const int DAYS_KEPT = 30;

    protected $attributes = [
        'status' => DeliveryStatus::Pending->value,
        'attempts' => 0,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'event_type' => WebhookEvent::class,
            'card_id' => 'integer',
            'project_id' => 'integer',
            'status' => DeliveryStatus::class,
            'attempts' => 'integer',
            'response_status' => 'integer',
            'last_attempt_at' => 'datetime',
            'next_attempt_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Webhook, $this>
     */
    public function webhook(): BelongsTo
    {
        return $this->belongsTo(Webhook::class);
    }

    /**
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::query()->where('created_at', '<=', now()->subDays(self::DAYS_KEPT));
    }
}
