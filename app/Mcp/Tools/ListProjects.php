<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Exceptions\InvalidRepoException;
use App\Mcp\Concerns\IgnoresBlanks;
use App\Mcp\Lookup;
use App\Mcp\ProjectAnswers;
use App\Models\Project;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list_projects')]
#[Title('List projects')]
#[Description('Lists the projects you can see, by name, with the number of cards each has on the board and where to find it in other apps ("links"). "icon" says whether it has one. Every filter is optional.')]
#[IsReadOnly]
#[IsOpenWorld(false)]
class ListProjects extends Tool
{
    use IgnoresBlanks;

    private const int PROJECTS_PER_PAGE = 50;

    public function schema(JsonSchema $schema): array
    {
        return [
            'search' => $schema->string()->description('Part of the name.'),
            'repo' => $schema->string()->description('The address of a git repo, to find its project. Any way of writing it works, such as git@github.com:example/app.git.'),
            'archived' => $schema->boolean()->description('Whether to list archived projects instead of the active ones.'),
            'page' => $schema->integer()->min(1)->description('The page to show, from "next_page" in the last answer.'),
        ];
    }

    public function handle(Request $request, Lookup $lookup, ProjectAnswers $answers): Response|ResponseFactory
    {
        $this->ignoreBlanks($request, 'page');
        $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'repo' => ['nullable', 'string', 'max:255'],
            'archived' => ['nullable', 'boolean'],
            'page' => ['nullable', 'integer', 'between:1,1000000'],
        ]);

        try {
            $repo = (new Project(['repo' => $request->get('repo')]))->repo;
        } catch (InvalidRepoException $refusal) {
            return Response::error($refusal->getMessage());
        }

        $page = (int) ($request->get('page') ?? 1);
        $search = trim((string) $request->get('search'));
        $projects = $lookup->projects($request->boolean('archived'))
            ->when($search !== '', fn (Builder $projects) => $projects->whereRaw('instr(lower(name), lower(?)) > 0', [$search]))
            ->when($repo !== null, fn (Builder $projects) => $projects->where('repo', $repo));
        $total = $projects->count();

        return Response::structured([
            'projects' => $answers->describeAll($projects->forPage($page, self::PROJECTS_PER_PAGE)->get()),
            'total' => $total,
            'next_page' => $total > $page * self::PROJECTS_PER_PAGE ? $page + 1 : null,
        ]);
    }
}
