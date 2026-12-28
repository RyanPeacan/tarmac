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

class ReplaceAdminToken
{
    public function __construct(private RecordActivity $recordActivity) {}

    /**
     * The old secret stops working at once. The new one acts as the admin who asked for it,
     * so nobody gets a secret that acts as someone else.
     *
     * @return string The new secret. Show it to the admin once.
     */
    public function handle(User $actor, AdminToken $token, AdminTokenLifetime $lifetime): string
    {
        return DB::transaction(function () use ($actor, $token, $lifetime): string {
            $actor->lockWhileSignedIn();
            $token = AdminToken::query()->lockForUpdate()->findOrFail($token->id);
            Gate::forUser($actor)->authorize('replace', $token);

            $token->user()->associate($actor)->save();

            $this->recordActivity->handle(ActivityEvent::TokenReplaced, $token, $actor, $token->describeForActivity());

            return $token->issueSecret($lifetime);
        });
    }
}
