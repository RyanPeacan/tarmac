<?php

declare(strict_types=1);

namespace App\Mcp\Concerns;

use App\Actions\Requests\HandleOnce;
use App\Models\Agent;
use App\Models\BoardList;
use App\Models\Card;
use App\Models\CardLink;
use App\Models\Comment;
use App\Models\Project;
use App\Models\User;
use App\Models\Webhook;
use Closure;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Arr;
use Laravel\Mcp\Request;

/**
 * For a tool with a $caller.
 */
trait ChangesOnce
{
    protected function requestIdSchema(JsonSchema $schema): Type
    {
        return $schema->string()->description('A new random ID for this request. If you get no answer, ask again with the same ID and arguments: it won\'t be done twice.');
    }

    /**
     * Makes a change that is safe to ask for again with the same "request_id".
     *
     * @template TResult of Card|Comment|CardLink|Project|BoardList|Webhook|null
     *
     * @param  Closure(): TResult  $change
     * @param  bool  $claims  Whether the change claims the card.
     * @return TResult
     */
    protected function once(HandleOnce $handleOnce, Request $request, Agent|User $actor, Closure $change, bool $claims = false): Card|Comment|CardLink|Project|BoardList|Webhook|null
    {
        $request->validate(['request_id' => ['nullable', 'string', 'max:255']]);
        $client = $this->caller->client;

        return $handleOnce->handle(
            $actor,
            $request->get('request_id'),
            [$client::class, $client->id, $this->name()],
            Arr::except(Arr::whereNotNull($request->all()), ['agent', 'request_id']),
            $change,
            $claims,
        );
    }
}
