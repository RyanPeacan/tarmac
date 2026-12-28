<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\McpClient;
use App\Models\User;

class McpClientPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->isAdmin();
    }

    public function create(User $actor): bool
    {
        return $actor->isAdmin();
    }

    public function update(User $actor, McpClient $client): bool
    {
        return $actor->isAdmin();
    }

    public function replace(User $actor, McpClient $client): bool
    {
        return $actor->isAdmin();
    }

    public function revoke(User $actor, McpClient $client): bool
    {
        return $actor->isAdmin();
    }
}
