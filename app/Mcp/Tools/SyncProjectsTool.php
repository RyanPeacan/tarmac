<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Actions\Projects\SyncProjects;
use App\Models\Agent;
use App\Models\Project;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('sync_projects')]
#[Title('Sync projects from another app')]
#[Description('Links projects from another app, on one or more machines, to the projects here, and creates the ones that are missing. Projects with the same repo become one. It never renames, deletes or restores a project, and you can send the same list again safely. "skipped" says what was left out and why: "archived" here, a "duplicate" in your list, "ignored" by this board\'s settings, or an "invalid_repo".')]
#[IsDestructive(false)]
#[IsIdempotent]
#[IsOpenWorld(false)]
class SyncProjectsTool extends ChangeTool
{
    private const int MAX_PROJECTS = 200;

    public function shouldRegister(): bool
    {
        return parent::shouldRegister() && ! $this->caller->projectAccess()->isLimited();
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'projects' => $schema->array()
                ->items($schema->object([
                    'app' => $schema->string()->description('A short code for the app, in lower case, such as t3code. Always use the same one.')->required(),
                    'machine_id' => $schema->string()->description('The ID of the machine or environment, as the app gives it.')->required(),
                    'machine' => $schema->string()->description('The name of that machine, for people to read.')->required(),
                    'project_id' => $schema->string()->description('The ID of the project in the app.')->required(),
                    'title' => $schema->string()->description('The name of the project in the app. Only used when the project is new here.')->required(),
                    'repo' => $schema->string()->description('The address of its git repo, such as github.com/example/app. Leave it out if it has none.'),
                ]))
                ->min(1)
                ->max(self::MAX_PROJECTS)
                ->description('The projects, at most '.self::MAX_PROJECTS.' at a time.')
                ->required(),
            ...parent::schema($schema),
        ];
    }

    public function handle(Request $request, SyncProjects $syncProjects): Response|ResponseFactory
    {
        return $this->attempt($request, function (Agent|User $actor) use ($request, $syncProjects): array {
            $id = ['required', 'string', 'max:191', 'regex:/^[\x21-\x7E]+$/D'];
            $validated = $request->validate([
                'projects' => ['required', 'array', 'list', 'max:'.self::MAX_PROJECTS],
                'projects.*' => ['required', 'array'],
                'projects.*.app' => ['required', 'string', 'max:50', 'regex:/^[a-z0-9][a-z0-9_-]*$/D'],
                'projects.*.machine_id' => $id,
                'projects.*.machine' => ['required', 'string', 'max:255'],
                'projects.*.project_id' => $id,
                'projects.*.title' => ['required', 'string', 'max:255'],
                'projects.*.repo' => ['nullable', 'string', 'max:255'],
            ], [
                'projects.*.app.regex' => 'Give ":attribute" as a short code in lower case, such as t3code.',
                'projects.*.machine_id.regex' => 'Give ":attribute" exactly as the app does, without spaces.',
                'projects.*.project_id.regex' => 'Give ":attribute" exactly as the app does, without spaces.',
            ]);

            $result = $syncProjects->handle($actor, $validated['projects']);
            $describe = fn (Project $project): array => $project->only(['id', 'name', 'repo']);

            return [
                'created' => array_map($describe, $result['created']),
                'changed' => array_map($describe, $result['changed']),
                'unchanged' => $result['unchanged'],
                'skipped' => array_map(fn (array $skipped): array => [
                    ...array_intersect_key($skipped['project'], array_flip(['machine_id', 'project_id', 'title'])),
                    'reason' => $skipped['reason']->value,
                ], $result['skipped']),
            ];
        });
    }
}
