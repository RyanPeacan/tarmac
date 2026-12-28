<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Caller;
use App\Mcp\Concerns\ChangesOnce;
use App\Mcp\Concerns\IgnoresBlanks;
use App\Models\Agent;
use App\Models\User;
use Closure;
use DomainException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;

/**
 * A tool that changes something. Read-only tokens and apps can't see or call it. Other
 * tokens get an "agent" argument, so add to parent::schema() instead of replacing it.
 */
abstract class ChangeTool extends Tool
{
    use ChangesOnce, IgnoresBlanks;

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

    /**
     * Makes the change, and tells the caller why when a rule of the board refuses it.
     *
     * @param  Closure(Agent|User): array<string, mixed>  $change  Answers with what the caller gets back.
     */
    protected function attempt(Request $request, Closure $change): Response|ResponseFactory
    {
        try {
            return Response::structured($change($this->actor($request)));
        } catch (DomainException $refusal) {
            return Response::error($refusal->getMessage());
        }
    }

    /**
     * @throws DomainException when a chat app, which acts as a person, wants to claim or watch a card
     */
    protected function agent(Agent|User $actor): Agent
    {
        return $actor instanceof Agent
            ? $actor
            : throw new DomainException("Only agents can claim or watch cards, and you act as {$actor->name}.");
    }

    protected function actor(Request $request): Agent|User
    {
        $request->validate(['agent' => ['nullable', 'string']]);

        return $this->caller->actor($request->get('agent'));
    }
}
