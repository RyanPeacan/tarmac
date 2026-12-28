<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\ConnectedApp;
use App\Models\User;

class ConnectedAppPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->isActive();
    }

    public function disconnect(User $actor, ConnectedApp $app): bool
    {
        return $app->user()->is($actor);
    }
}
