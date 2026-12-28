<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\UserStatus;
use App\Models\User;

class UserPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->isAdmin();
    }

    public function invite(User $actor): bool
    {
        return $actor->isAdmin();
    }

    public function resendInvite(User $actor, User $user): bool
    {
        return $actor->isAdmin() && $user->status === UserStatus::Invited;
    }

    public function cancelInvite(User $actor, User $user): bool
    {
        return $actor->isAdmin() && $user->status === UserStatus::Invited;
    }

    public function deactivate(User $actor, User $user): bool
    {
        return $actor->isAdmin() && $user->isActive();
    }

    public function reactivate(User $actor, User $user): bool
    {
        return $actor->isAdmin() && $user->status === UserStatus::Deactivated;
    }

    public function changeRole(User $actor, User $user): bool
    {
        return $actor->isAdmin();
    }

    public function resetTwoFactor(User $actor, User $user): bool
    {
        return $actor->isAdmin() && ! $actor->is($user) && $user->app_authentication_secret !== null;
    }

    public function setProjectLimits(User $actor, User $user): bool
    {
        return $actor->isAdmin();
    }
}
