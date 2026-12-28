<?php

declare(strict_types=1);

namespace App\Actions\AdminTokens;

use App\Actions\Activity\RecordActivity;
use App\Enums\ActivityEvent;
use App\Models\AdminToken;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class RevokeAdminToken
{
    public function __construct(private RecordActivity $recordActivity) {}

    public function handle(User $actor, AdminToken $token): void
    {
        DB::transaction(function () use ($actor, $token): void {
            $token = AdminToken::query()->lockForUpdate()->findOrFail($token->id);
            Gate::forUser($actor)->authorize('revoke', $token);

            $token->revoke();

            $this->recordActivity->handle(ActivityEvent::TokenRevoked, $token, $actor, $token->describeForActivity());
        });
    }
}
