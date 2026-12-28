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

class ReplaceToken
{
    public function __construct(private RecordActivity $recordActivity) {}

    /**
     * The old secret stops working at once.
     *
     * @return string The new secret. Show it to the admin once.
     */
    public function handle(User $actor, McpClient $client, TokenLifetime $lifetime): string
    {
        return DB::transaction(function () use ($actor, $client, $lifetime): string {
            $actor->lockWhileSignedIn();
            $client = McpClient::query()->lockForUpdate()->findOrFail($client->id);
            Gate::forUser($actor)->authorize('replace', $client);

            $this->recordActivity->handle(ActivityEvent::TokenReplaced, $client, $actor);

            return $client->issueSecret($lifetime);
        });
    }
}
