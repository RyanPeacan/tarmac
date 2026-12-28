<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\User;

class ActivityPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->isAdmin();
    }
}
