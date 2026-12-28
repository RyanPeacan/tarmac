<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Caller;
use App\Models\Agent;
use App\Models\ConnectedApp;
use App\Models\McpClient;
use App\Models\Project;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('whoami')]
#[Title('Who am I')]
#[Description('Shows who you act as, which projects you can see, and whether you can change anything. Call this first.')]
#[IsReadOnly]
class WhoAmI extends Tool
{
    public function handle(Caller $caller): ResponseFactory
    {
        $client = $caller->client;

        return Response::structured([
            ...($client instanceof McpClient ? $this->describeToken($client) : $this->describeApp($client)),
            'must_name_agent' => $caller->mustNameAgent(),
            'permissions' => [
                'read' => true,
                'change' => $caller->canChange(),
            ],
            'all_projects' => ! $caller->projectAccess()->isLimited(),
            'projects' => Project::query()
                ->visibleTo($client)
                ->whereNull('archived_at')
                ->orderBy('name')
                ->get(['id', 'name', 'repo'])
                ->toArray(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function describeToken(McpClient $token): array
    {
        return [
            'token' => [
                'name' => $token->name,
                'expires_at' => $token->token?->expires_at?->toIso8601ZuluString(),
            ],
            'agents' => $token->agents->map(fn (Agent $agent): array => $agent->only(['id', 'name', 'description']))->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function describeApp(ConnectedApp $app): array
    {
        return [
            'person' => ['name' => $app->user->name],
            'app' => ['name' => $app->name],
        ];
    }
}
