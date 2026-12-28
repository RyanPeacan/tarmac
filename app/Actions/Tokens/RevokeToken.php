<?php

declare(strict_types=1);

namespace App\Actions\Tokens;

use App\Actions\Activity\RecordActivity;
use App\Enums\ActivityEvent;
use App\Models\McpClient;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class RevokeToken
{
    public function __construct(private RecordActivity $recordActivity) {}

    public function handle(User $actor, McpClient $client): void
    {
        DB::transaction(function () use ($actor, $client): void {
            $client = McpClient::query()->lockForUpdate()->findOrFail($client->id);
            Gate::forUser($actor)->authorize('revoke', $client);

            $client->tokens()->delete();
            $client->delete();

            $this->recordActivity->handle(ActivityEvent::TokenRevoked, $client, $actor);
        });
    }
}
