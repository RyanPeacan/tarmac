<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Actions\Projects\CreateProject;
use App\Actions\Requests\HandleOnce;
use App\Enums\Color;
use App\Mcp\Caller;
use App\Mcp\Lookup;
use App\Mcp\ProjectAnswers;
use App\Models\Agent;
use App\Models\Project;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('create_project')]
#[Title('Create a project')]
#[Description('Adds a project for cards to belong to. Look for an existing one first, with "repo" or "search" in list_projects, also among the archived ones.')]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class CreateProjectTool extends ChangeTool
{
    public function __construct(Caller $caller, private Lookup $lookup, private ProjectAnswers $answers)
    {
        parent::__construct($caller);
    }

    public function shouldRegister(): bool
    {
        return parent::shouldRegister() && ! $this->caller->projectAccess()->isLimited();
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->description('The name, at most 255 characters.')->required(),
            'color' => $schema->string()->enum(Color::class)->description('The colour on the board. The default is blue.'),
            'repo' => $schema->string()->description('The address of its git repo, such as github.com/example/app.'),
            ...parent::schema($schema),
            'request_id' => $this->requestIdSchema($schema),
        ];
    }

    public function handle(Request $request, HandleOnce $handleOnce, CreateProject $createProject): Response|ResponseFactory
    {
        return $this->attempt($request, function (Agent|User $actor) use ($request, $handleOnce, $createProject): array {
            $this->ignoreBlanks($request, 'color');
            $request->validate([
                'name' => ['required', 'string', 'max:255'],
                'color' => ['nullable', Rule::enum(Color::class)],
                'repo' => ['nullable', 'string', 'max:255'],
            ]);

            $project = $this->once($handleOnce, $request, $actor, fn (): Project => $createProject->handle(
                $actor,
                trim($request->get('name')),
                Color::from($request->get('color') ?? Color::Blue->value),
                $request->get('repo'),
            ));

            return ['project' => $this->answers->describe($this->lookup->project($project->id))];
        });
    }
}
