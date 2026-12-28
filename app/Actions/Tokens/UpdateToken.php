<?php

declare(strict_types=1);

namespace App\Actions\Tokens;

use App\Actions\Activity\RecordActivity;
use App\Enums\ActivityEvent;
use App\Models\McpClient;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class UpdateToken
{
    public function __construct(private RecordActivity $recordActivity) {}

    /**
     * @param  list<int>  $agentIds
     * @param  list<int>|null  $projectIds  Null means every project.
     */
    public function handle(User $actor, McpClient $client, string $name, array $agentIds, ?array $projectIds, bool $isReadOnly): void
    {
        DB::transaction(function () use ($actor, $client, $name, $agentIds, $projectIds, $isReadOnly): void {
            $actor->lockWhileSignedIn();
            $client = McpClient::query()->lockForUpdate()->findOrFail($client->id);
            Gate::forUser($actor)->authorize('update', $client);

            $previousName = $client->name;
            $client->update([
                'name' => $name,
                'is_read_only' => $isReadOnly,
                'has_project_limits' => $projectIds !== null,
            ]);
            $changes = [
                ...array_filter($client->agents()->sync($agentIds)),
                ...array_filter($client->limitedProjects()->sync($projectIds ?? [])),
            ];

            if ($client->wasChanged() || $changes !== []) {
                $this->recordActivity->handle(ActivityEvent::TokenEdited, $client, $actor, [
                    ...$client->describeForActivity(),
                    'previous_name' => $previousName,
                ]);
            }
        });
    }
}
