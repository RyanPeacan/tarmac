<?php

declare(strict_types=1);

namespace App\Actions\Requests;

use App\Actions\Board\BoardTransaction;
use App\Exceptions\ClaimEndedException;
use App\Exceptions\RequestIdReusedException;
use App\Models\Agent;
use App\Models\Card;
use App\Models\HandledRequest;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\Gate;

class HandleOnce
{
    public function __construct(private BoardTransaction $board) {}

    /**
     * Makes a change unless the same caller already made it with this request ID. Then it
     * answers with the same card, which the actor may no longer be allowed to see.
     *
     * @param  list<string|int>  $caller  What tells this caller and tool apart from every other.
     * @param  array<string, mixed>  $arguments
     * @param  Closure(): ?Card  $change  Runs in a BoardTransaction. Null means nothing was changed, so nothing is remembered.
     *
     * @throws RequestIdReusedException
     * @throws ClaimEndedException when the request claimed the card, and that claim is over
     */
    public function handle(User|Agent $actor, ?string $requestId, array $caller, array $arguments, Closure $change): ?Card
    {
        return $this->board->run(function () use ($actor, $requestId, $caller, $arguments, $change): ?Card {
            if (blank($requestId)) {
                return $change();
            }

            ksort($arguments);
            $key = $this->hash([$actor::class, $actor->id, ...$caller, $requestId]);
            $earlier = HandledRequest::query()->firstWhere('key', $key);

            if ($earlier !== null) {
                if ($earlier->arguments !== $this->hash($arguments)) {
                    throw new RequestIdReusedException;
                }

                $card = $earlier->card;
                $claimIsOver = $earlier->claim_id !== null && ($earlier->claim_id !== $card->claim_id || ! $card->isClaimed());

                return $claimIsOver && Gate::forUser($actor)->allows('view', $card) ? throw new ClaimEndedException($card) : $card;
            }

            $card = $change();

            if ($card !== null) {
                HandledRequest::create(['key' => $key, 'arguments' => $this->hash($arguments), 'card_id' => $card->id, 'claim_id' => $card->claim_id]);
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
