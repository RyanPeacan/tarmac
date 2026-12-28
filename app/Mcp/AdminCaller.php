<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Models\AdminToken;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;

/**
 * Who is calling a tool on /mcp/admin.
 */
final readonly class AdminCaller
{
    public function __construct(#[CurrentUser] public AdminToken $client) {}

    public function admin(): User
    {
        return $this->client->user->actingViaAdminToken($this->client);
    }
}
