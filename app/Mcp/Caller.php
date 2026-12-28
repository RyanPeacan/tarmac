<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Access\ProjectAccess;
use App\Models\Agent;
use App\Models\ConnectedApp;
use App\Models\McpClient;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Attributes\CurrentUser;

/**
 * Who is calling an MCP tool. Every tool finds out here, so the rules are the same.
 */
final readonly class Caller
{
    /**
     * @param  McpClient|ConnectedApp  $client  An agent token, or a chat app that acts as a person.
     */
    public function __construct(#[CurrentUser] public McpClient|ConnectedApp $client) {}

    public function canChange(): bool
    {
        return ! $this->client->is_read_only;
    }

    /**
     * Only agents claim and watch cards, so a chat app can't: it acts as a person.
     */
    public function canActAsAgent(): bool
    {
        return $this->canChange() && $this->client instanceof McpClient;
    }

    public function mustNameAgent(): bool
    {
        return count($this->agentNames()) > 1;
    }

    /**
     * The agents a token speaks for. A chat app has none.
     *
     * @return list<string>
     */
    public function agentNames(): array
    {
        return $this->client instanceof McpClient ? array_values($this->client->agents->pluck('name')->all()) : [];
    }

    public function projectAccess(): ProjectAccess
    {
        return $this->client->projectAccess();
    }

    /**
     * Who makes a change: the agent, with the access of its token, or the person who
     * connected the chat app.
     *
     * @throws AuthorizationException with a message for the caller
     */
    public function actor(?string $agentName): Agent|User
    {
        if (! $this->canChange()) {
            throw new AuthorizationException($this->client instanceof McpClient ? 'This token is read-only.' : 'This app is read-only.');
        }

        if ($this->client instanceof ConnectedApp) {
            if (filled($agentName)) {
                throw new AuthorizationException("You act as {$this->client->user->name}, so leave out \"agent\".");
            }

            return $this->client->user->actingVia($this->client->name);
        }

        $agents = $this->client->agents;

        if (blank($agentName)) {
            $agent = $agents->count() === 1 ? $agents->first() : null;
        } else {
            $agent = $agents->first(fn (Agent $agent): bool => $agent->isNamed($agentName));
        }

        if ($agent === null) {
            throw new AuthorizationException('Say which agent is acting, in "agent". This token speaks for: '.implode(', ', $this->agentNames()).'.');
        }

        return $agent->actingWith($this->projectAccess(), $this->client->name);
    }
}
