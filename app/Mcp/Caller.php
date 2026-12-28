<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Models\Agent;
use App\Models\McpClient;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Attributes\Authenticated;

/**
 * Who is calling an MCP tool. Every tool finds out here, so the rules are the same.
 */
final readonly class Caller
{
    public function __construct(#[Authenticated('mcp')] public McpClient $client) {}

    public function canChange(): bool
    {
        return ! $this->client->is_read_only;
    }

    public function mustNameAgent(): bool
    {
        return $this->client->agents->count() > 1;
    }

    /**
     * The agent that makes a change, with the access of its token.
     *
     * @throws AuthorizationException with a message for the caller
     */
    public function actingAgent(?string $name): Agent
    {
        if (! $this->canChange()) {
            throw new AuthorizationException('This token is read-only.');
        }

        $agents = $this->client->agents;

        if (blank($name)) {
            $agent = $agents->count() === 1 ? $agents->first() : null;
        } else {
            $agent = $agents->first(fn (Agent $agent): bool => $agent->isNamed($name));
        }

        if ($agent === null) {
            throw new AuthorizationException('Say which agent is acting, in "agent". This token speaks for: '.$agents->pluck('name')->implode(', ').'.');
        }

        return $agent->actingWith($this->client->projectAccess(), $this->client->name);
    }
}
