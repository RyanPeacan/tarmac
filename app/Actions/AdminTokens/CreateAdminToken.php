<?php

declare(strict_types=1);

namespace App\Actions\AdminTokens;

use App\Actions\Activity\RecordActivity;
use App\Enums\ActivityEvent;
use App\Enums\AdminTokenLifetime;
use App\Models\AdminToken;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class CreateAdminToken
{
    public function __construct(private RecordActivity $recordActivity) {}

    /**
     * @param  list<string>  $allowedIps  Addresses and ranges. Empty means any.
     * @return string The secret. Show it to the admin once.
     */
    public function handle(User $actor, string $name, array $allowedIps, AdminTokenLifetime $lifetime): string
    {
        return DB::transaction(function () use ($actor, $name, $allowedIps, $lifetime): string {
            $actor->lockWhileSignedIn();
            Gate::forUser($actor)->authorize('create', AdminToken::class);

            $token = new AdminToken(['name' => $name, 'allowed_ips' => $allowedIps]);
            $token->user()->associate($actor)->save();

            $this->recordActivity->handle(ActivityEvent::TokenCreated, $token, $actor, $token->describeForActivity());

            return $token->issueSecret($lifetime);
        });
    }
}
