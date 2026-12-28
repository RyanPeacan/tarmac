<?php

declare(strict_types=1);

namespace App\Actions\Tokens;

use App\Actions\Activity\RecordActivity;
use App\Enums\ActivityEvent;
use App\Enums\TokenLifetime;
use App\Models\McpClient;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class CreateToken
{
    public function __construct(private RecordActivity $recordActivity) {}

    /**
     * @param  list<int>  $agentIds
     * @param  list<int>|null  $projectIds  Null means every project.
     * @return string The secret. Show it to the admin once.
     */
    public function handle(User $actor, string $name, array $agentIds, ?array $projectIds, bool $isReadOnly, TokenLifetime $lifetime): string
    {
        return DB::transaction(function () use ($actor, $name, $agentIds, $projectIds, $isReadOnly, $lifetime): string {
            $actor->lockWhileSignedIn();
            Gate::forUser($actor)->authorize('create', McpClient::class);

            $client = McpClient::create([
                'name' => $name,
                'is_read_only' => $isReadOnly,
                'has_project_limits' => $projectIds !== null,
            ]);
            $client->agents()->sync($agentIds);
            $client->limitedProjects()->sync($projectIds ?? []);

            $this->recordActivity->handle(ActivityEvent::TokenCreated, $client, $actor, $client->describeForActivity());

            return $client->issueSecret($lifetime);
        });
    }
}
