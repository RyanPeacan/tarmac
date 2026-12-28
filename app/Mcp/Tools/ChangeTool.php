<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Caller;
use App\Models\Agent;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tool;

/**
 * A tool that changes something. Read-only tokens can't see or call it. Every other
 * one gets an "agent" argument, so add to parent::schema() instead of replacing it.
 */
abstract class ChangeTool extends Tool
{
    public function __construct(protected Caller $caller) {}

    public function shouldRegister(): bool
    {
        return $this->caller->canChange();
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        $agent = $schema->string()
            ->enum($this->caller->client->agents->pluck('name')->all())
            ->description('The agent making this change.');

        return ['agent' => $this->caller->mustNameAgent() ? $agent->required() : $agent];
    }

    protected function actingAgent(Request $request): Agent
    {
        $request->validate(['agent' => ['nullable', 'string']]);

        return $this->caller->actingAgent($request->get('agent'));
    }
}
