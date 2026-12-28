<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Caller;
use App\Models\Agent;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tool;

/**
 * A tool that changes something. Read-only tokens and apps can't see or call it. Other
 * tokens get an "agent" argument, so add to parent::schema() instead of replacing it.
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
        $agents = $this->caller->agentNames();

        if ($agents === []) {
            return [];
        }

        $agent = $schema->string()
            ->enum($agents)
            ->description('The agent making this change.');

        return ['agent' => $this->caller->mustNameAgent() ? $agent->required() : $agent];
    }

    protected function actor(Request $request): Agent|User
    {
        $request->validate(['agent' => ['nullable', 'string']]);

        return $this->caller->actor($request->get('agent'));
    }
}
