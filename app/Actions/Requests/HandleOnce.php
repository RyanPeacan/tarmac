<?php

declare(strict_types=1);

namespace App\Actions\Requests;

use App\Actions\Board\BoardTransaction;
use App\Exceptions\ClaimEndedException;
use App\Exceptions\RequestIdReusedException;
use App\Exceptions\RequestResultGoneException;
use App\Models\Agent;
use App\Models\BoardList;
use App\Models\Card;
use App\Models\CardLink;
use App\Models\Comment;
use App\Models\HandledRequest;
use App\Models\Project;
use App\Models\User;
use App\Models\Webhook;
use Closure;
use Illuminate\Support\Facades\Gate;

class HandleOnce
{
    public function __construct(private BoardTransaction $board) {}

    /**
     * Makes a change unless the same caller already made it with this request ID. Then it
     * answers with the same result, which the actor may no longer be allowed to see.
     *
     * @template TResult of Card|Comment|CardLink|Project|BoardList|Webhook|null
     *
     * @param  list<string|int>  $caller  What tells this caller and tool apart from every other.
     * @param  array<string, mixed>  $arguments
     * @param  Closure(): TResult  $change  Runs in a BoardTransaction. Null means nothing was changed, so nothing is remembered.
     * @param  bool  $claims  Whether the change claims the card, so it can only be repeated while that claim lasts.
     * @return TResult
     *
     * @throws RequestIdReusedException
     * @throws RequestResultGoneException
     * @throws ClaimEndedException when the request claimed the card, and that claim is over
     */
    public function handle(User|Agent $actor, ?string $requestId, array $caller, array $arguments, Closure $change, bool $claims = false): Card|Comment|CardLink|Project|BoardList|Webhook|null
    {
        return $this->board->run(function () use ($actor, $requestId, $caller, $arguments, $change, $claims): Card|Comment|CardLink|Project|BoardList|Webhook|null {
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

                /** @var TResult $result */
                $result = $earlier->result ?? throw new RequestResultGoneException;
                $claimIsOver = $earlier->claim_id !== null && $result instanceof Card
                    && ($earlier->claim_id !== $result->claim_id || ! $result->isClaimed());

                return $claimIsOver && Gate::forUser($actor)->allows('view', $result) ? throw new ClaimEndedException($result) : $result;
            }

            $result = $change();

            if ($result !== null) {
                $request = new HandledRequest([
                    'key' => $key,
                    'arguments' => $this->hash($arguments),
                    'claim_id' => $claims && $result instanceof Card ? $result->claim_id : null,
                ]);
                $request->result()->associate($result);
                $request->save();
            }

            return $result;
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
