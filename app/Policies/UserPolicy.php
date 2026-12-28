<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Role;
use App\Enums\UserStatus;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class UserPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->canAdministrate();
    }

    public function invite(User $actor): bool
    {
        return $actor->canAdministrate();
    }

    public function inviteAdmin(User $actor): bool
    {
        return $actor->isAdmin();
    }

    public function resendInvite(User $actor, User $user): bool
    {
        return $actor->isAdmin() && $user->status === UserStatus::Invited;
    }

    public function cancelInvite(User $actor, User $user): Response
    {
        return $this->manage($actor, $user, UserStatus::Invited);
    }

    public function deactivate(User $actor, User $user): Response
    {
        return $this->manage($actor, $user, UserStatus::Active);
    }

    public function reactivate(User $actor, User $user): Response
    {
        return $this->manage($actor, $user, UserStatus::Deactivated);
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

    private function manage(User $actor, User $user, UserStatus $needed): Response
    {
        return match (true) {
            ! $actor->canAdministrate() => Response::deny(),
            $user->role === Role::Admin && ! $actor->isAdmin() => Response::deny("{$user->name} is an admin. Admins can only be changed on the website."),
            $user->status !== $needed => Response::deny("{$user->name} is {$user->status->value}, not {$needed->value}."),
            default => Response::allow(),
        };
    }
}
