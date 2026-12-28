<?php

declare(strict_types=1);

namespace App\Actions\Agents;

use App\Actions\Activity\RecordActivity;
use App\Enums\ActivityEvent;
use App\Enums\Color;
use App\Exceptions\AgentExistsException;
use App\Models\Agent;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class SaveAgent
{
    public function __construct(private RecordActivity $recordActivity) {}

    /**
     * @param  Agent  $agent  A new one to create it.
     *
     * @throws AgentExistsException
     */
    public function handle(User $actor, Agent $agent, string $name, Color $color, ?string $description): Agent
    {
        try {
            return DB::transaction(function () use ($actor, $agent, $name, $color, $description): Agent {
                if ($agent->exists) {
                    $agent = Agent::query()->lockForUpdate()->findOrFail($agent->id);
                    Gate::forUser($actor)->authorize('update', $agent);
                } else {
                    Gate::forUser($actor)->authorize('create', Agent::class);
                }

                $taken = Agent::query()->whereKeyNot($agent->id)->get()->contains(fn (Agent $other): bool => $other->isNamed($name));

                if ($taken) {
                    throw new AgentExistsException;
                }

                $previousName = $agent->name;
                $agent->fill(['name' => $name, 'color' => $color, 'description' => $description]);

                if ($agent->isClean()) {
                    return $agent;
                }

                $changed = implode(', ', array_keys($agent->getDirty()));
                $agent->save();

                $agent->wasRecentlyCreated
                    ? $this->recordActivity->handle(ActivityEvent::AgentCreated, $agent, $actor)
                    : $this->recordActivity->handle(ActivityEvent::AgentEdited, $agent, $actor, [
                        'changed' => $changed,
                        'previous_name' => $previousName,
                    ]);

                return $agent;
            });
        } catch (UniqueConstraintViolationException) {
            // MySQL also counts names that differ only in accents as the same.
            throw new AgentExistsException;
        }
    }
}
