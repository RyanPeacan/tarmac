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
use Symfony\Component\HttpFoundation\Response;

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
 * @property Carbon|null $next_attempt_at Never null while it is pending.
 * @property Carbon $created_at
 * @property-read Webhook $webhook
 * @property-read Card|null $card
 */
#[Fillable(['event_id', 'event_type', 'card_id', 'project_id', 'body', 'attempts', 'status', 'response_status', 'error', 'last_attempt_at', 'next_attempt_at'])]
class WebhookDelivery extends Model
{
    use MassPrunable;

    public const UPDATED_AT = null;

    public const int DAYS_KEPT = 30;

    public const int JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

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
     * @return BelongsTo<Card, $this>
     */
    public function card(): BelongsTo
    {
        return $this->belongsTo(Card::class)->withTrashed();
    }

    /**
     * What came of the last attempt, such as "404 Not Found".
     */
    public function outcome(): ?string
    {
        return $this->response_status === null
            ? $this->error
            : trim("{$this->response_status} ".(Response::$statusTexts[$this->response_status] ?? ''));
    }

    /**
     * Whether the webhook may know about the project the card landed in, and the one it is in now.
     */
    public function isAllowed(): bool
    {
        if ($this->event_type === WebhookEvent::Test) {
            return true;
        }

        $access = $this->webhook->projectAccess();

        return $access->allows($this->project_id) && ($this->card === null || $access->allows($this->card->project_id));
    }

    /**
     * The body, with the card's title and the comment as they are now when the webhook gets card
     * text. They are never stored here, so they are gone once deleted, or once the webhook's switch is off.
     */
    public function bodyToSend(): string
    {
        if (! $this->webhook->includes_text || $this->card === null || $this->card->trashed()) {
            return $this->body;
        }

        $body = json_decode($this->body, true, flags: JSON_THROW_ON_ERROR);
        $body['data']['card']['title'] = $this->card->title;

        if ($this->event_type === WebhookEvent::CommentCreated) {
            $body['data']['comment']['text'] = $this->card->comments()->whereKey($body['data']['comment']['id'])->value('body');
        }

        return json_encode($body, self::JSON_FLAGS);
    }

    /**
     * Starts an attempt, unless it isn't time yet or another worker has started it.
     *
     * @param  int  $seconds  How long the attempt can take. After that, another worker may start one.
     */
    public function startAttempt(int $seconds): bool
    {
        $started = static::query()
            ->whereKey($this->id)
            ->where('status', DeliveryStatus::Pending)
            ->where('next_attempt_at', '<=', now())
            ->increment('attempts', 1, [
                'last_attempt_at' => now(),
                'next_attempt_at' => now()->addSeconds($seconds),
                'response_status' => null,
                'error' => null,
            ]);

        return $started === 1 && $this->refresh()->exists;
    }

    /**
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::query()->where('created_at', '<=', now()->subDays(self::DAYS_KEPT));
    }
}
