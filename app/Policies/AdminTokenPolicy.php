<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\AdminToken;
use App\Models\User;

class AdminTokenPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->isAdmin();
    }

    public function create(User $actor): bool
    {
        return $actor->isAdmin();
    }

    public function update(User $actor, AdminToken $token): bool
    {
        return $actor->isAdmin();
    }

    public function replace(User $actor, AdminToken $token): bool
    {
        return $actor->isAdmin();
    }

    public function revoke(User $actor, AdminToken $token): bool
    {
        return $actor->isAdmin();
    }
}
