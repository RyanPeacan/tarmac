<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Actions\Projects\UpdateProject;
use App\Enums\Color;
use App\Mcp\Caller;
use App\Mcp\Lookup;
use App\Mcp\ProjectAnswers;
use App\Models\Agent;
use App\Models\Project;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('update_project')]
#[Title('Edit a project')]
#[Description('Changes the name, colour or repo of a project. What you leave out stays as it is. People archive and restore projects on the website.')]
#[IsDestructive]
#[IsOpenWorld(false)]
class UpdateProjectTool extends ChangeTool
{
    public function __construct(Caller $caller, private Lookup $lookup, private ProjectAnswers $answers)
    {
        parent::__construct($caller);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'project' => $schema->union(['string', 'integer'])->description('The name or ID of the project.')->required(),
            'name' => $schema->string()->description('The new name, at most 255 characters.'),
            'color' => $schema->string()->enum(Color::class)->description('The new colour on the board.'),
            ...($this->caller->projectAccess()->isLimited() ? [] : [
                'repo' => $schema->string()->description('The address of its git repo, such as github.com/example/app. Give "" for none.'),
            ]),
            ...parent::schema($schema),
        ];
    }

    public function handle(Request $request, UpdateProject $updateProject): Response|ResponseFactory
    {
        return $this->attempt($request, function (Agent|User $actor) use ($request, $updateProject): array {
            $this->ignoreBlanks($request, 'color');
            $request->validate([
                'name' => ['nullable', 'string', 'max:255'],
                'color' => ['nullable', Rule::enum(Color::class)],
                'repo' => ['nullable', 'string', 'max:255'],
            ]);
            [$name, $color, $repo] = array_map(fn (string $argument): ?string => $request->get($argument), ['name', 'color', 'repo']);

            if ($name === null && $color === null && $repo === null) {
                throw ValidationException::withMessages(['project' => 'Give at least one thing to change: "name", "color" or "repo".']);
            }

            if ($repo !== null && $this->caller->projectAccess()->isLimited()) {
                throw ValidationException::withMessages(['repo' => 'You can only change the repo with access to every project.']);
            }

            if ($name !== null && trim($name) === '') {
                throw ValidationException::withMessages(['name' => 'A project needs a name.']);
            }

            $id = $this->lookup->project($request->get('project'))->id;

            DB::transaction(function () use ($actor, $id, $name, $color, $repo, $updateProject): void {
                $project = Project::query()->lockForUpdate()->findOrFail($id);

                $updateProject->handle(
                    $actor,
                    $project,
                    $name === null ? $project->name : trim($name),
                    $color === null ? $project->color : Color::from($color),
                    $repo ?? $project->repo,
                );
            });

            return ['project' => $this->answers->describe($this->lookup->project($id))];
        });
    }
}
