<?php

declare(strict_types=1);

namespace App\Actions\Users;

use App\Actions\Activity\RecordActivity;
use App\Enums\ActivityEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class ResetTwoFactor
{
    public function __construct(private RecordActivity $recordActivity) {}

    public function handle(User $actor, User $user): void
    {
        DB::transaction(function () use ($actor, $user): void {
            $actor->lockWhileSignedIn($user);
            $user = User::query()->lockForUpdate()->findOrFail($user->id);
            Gate::forUser($actor)->authorize('resetTwoFactor', $user);

            $user->disconnectApps();
            $user->revokeAdminTokens();
            $user->revokeSessions()->forceFill([
                'app_authentication_secret' => null,
                'app_authentication_recovery_codes' => null,
            ])->save();

            $this->recordActivity->handle(ActivityEvent::TwoFactorReset, $user, $actor);
        });
    }
}
