<?php

declare(strict_types=1);

namespace App\Actions\Users;

use App\Actions\Activity\RecordActivity;
use App\Enums\ActivityEvent;
use App\Enums\UserStatus;
use App\Exceptions\LastAdminException;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class DeactivateUser
{
    public function __construct(
        private EnsureAnotherActiveAdmin $ensureAnotherActiveAdmin,
        private RecordActivity $recordActivity,
    ) {}

    /**
     * @throws LastAdminException
     */
    public function handle(User $actor, User $user): void
    {
        DB::transaction(function () use ($actor, $user): void {
            $this->ensureAnotherActiveAdmin->handle($user);

            $user = User::query()->lockForUpdate()->findOrFail($user->id);
            Gate::forUser($actor)->authorize('deactivate', $user);

            $user->disconnectApps();
            $user->revokeAdminTokens();
            $user->revokeSessions()->forceFill(['status' => UserStatus::Deactivated])->save();

            $this->recordActivity->handle(ActivityEvent::UserDeactivated, $user, $actor);
        });
    }
}
