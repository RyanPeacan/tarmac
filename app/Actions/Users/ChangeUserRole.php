<?php

declare(strict_types=1);

namespace App\Actions\Users;

use App\Actions\Activity\RecordActivity;
use App\Enums\ActivityEvent;
use App\Enums\Role;
use App\Exceptions\LastAdminException;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class ChangeUserRole
{
    public function __construct(
        private EnsureAnotherActiveAdmin $ensureAnotherActiveAdmin,
        private RecordActivity $recordActivity,
    ) {}

    /**
     * @throws LastAdminException
     */
    public function handle(User $actor, User $user, Role $role): void
    {
        DB::transaction(function () use ($actor, $user, $role): void {
            if ($role !== Role::Admin) {
                $this->ensureAnotherActiveAdmin->handle($user);
            }

            $actor->lockWhileSignedIn($user);
            $user = User::query()->lockForUpdate()->findOrFail($user->id);
            Gate::forUser($actor)->authorize('changeRole', $user);

            if ($user->role === $role) {
                return;
            }

            $previous = $user->role;
            $user->revokeAdminTokens();
            $user->revokeSessions()->forceFill(['role' => $role])->save();

            $this->recordActivity->handle(ActivityEvent::UserRoleChanged, $user, $actor, [
                'from' => $previous->value,
                'to' => $role->value,
            ]);
        });
    }
}
