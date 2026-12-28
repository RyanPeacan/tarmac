<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\User;
use App\Models\Webhook;

class WebhookPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->isAdmin();
    }

    public function create(User $actor): bool
    {
        return $actor->isAdmin();
    }

    public function update(User $actor, Webhook $webhook): bool
    {
        return $actor->isAdmin();
    }

    public function delete(User $actor, Webhook $webhook): bool
    {
        return $actor->isAdmin();
    }
}
