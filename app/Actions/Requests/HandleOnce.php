<?php

declare(strict_types=1);

namespace App\Actions\Requests;

use App\Actions\Board\BoardTransaction;
use App\Exceptions\RequestIdReusedException;
use App\Models\Card;
use App\Models\HandledRequest;
use Closure;

class HandleOnce
{
    public function __construct(private BoardTransaction $board) {}

    /**
     * Makes a change unless the same caller already made it with this request ID. Then it
     * answers with the same card, which the caller may no longer be allowed to see.
     *
     * @param  list<string|int>  $caller  What tells this caller and tool apart from every other.
     * @param  array<string, mixed>  $arguments
     * @param  Closure(): ?Card  $change  Runs in a BoardTransaction. Null means nothing was changed, so nothing is remembered.
     *
     * @throws RequestIdReusedException
     */
    public function handle(?string $requestId, array $caller, array $arguments, Closure $change): ?Card
    {
        return $this->board->run(function () use ($requestId, $caller, $arguments, $change): ?Card {
            if (blank($requestId)) {
                return $change();
            }

            ksort($arguments);
            $key = $this->hash([...$caller, $requestId]);
            $earlier = HandledRequest::query()->firstWhere('key', $key);

            if ($earlier !== null) {
                return $earlier->arguments === $this->hash($arguments) ? $earlier->card : throw new RequestIdReusedException;
            }

            $card = $change();

            if ($card !== null) {
                HandledRequest::create(['key' => $key, 'arguments' => $this->hash($arguments), 'card_id' => $card->id]);
            }

            return $card;
        });
    }

    /**
     * @param  array<mixed>  $values
     */
    private function hash(array $values): string
    {
        return hash('sha256', json_encode($values, JSON_THROW_ON_ERROR));
    }
}
