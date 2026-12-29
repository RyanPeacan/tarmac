<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Actions\Cards\CreateFileAddress;
use App\Mcp\Caller;
use App\Mcp\Lookup;
use App\Mcp\ProjectAnswers;
use App\Models\Agent;
use App\Models\Project;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('start_project_icon_upload')]
#[Title('Start an upload of a project icon')]
#[Description('Gives you an address to send a small image to, which becomes the icon of the project and replaces the one it has. Look for a favicon or app icon in the project\'s repo. Takes PNG, JPEG, GIF and WebP, up to 256 KB and 512 × 512 pixels, so convert an SVG or ICO file to PNG first. Send the file itself with PUT, such as: curl -T icon.png "<url>". No token is needed, so keep the address to yourself. It works once, for 10 minutes. If a file is refused, the answer says why, and you can send another one to the same address.')]
#[IsDestructive]
#[IsOpenWorld(false)]
class StartProjectIconUploadTool extends ChangeTool
{
    public function __construct(Caller $caller, private Lookup $lookup, private ProjectAnswers $answers)
    {
        parent::__construct($caller);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'project' => $schema->union(['string', 'integer'])->description('The name or ID of the project.')->required(),
            ...parent::schema($schema),
        ];
    }

    public function handle(Request $request, CreateFileAddress $createAddress): Response|ResponseFactory
    {
        return $this->attempt($request, function (Agent|User $actor) use ($request, $createAddress): array {
            $project = $this->lookup->project($request->get('project'));
            Gate::forUser($actor)->authorize('update', $project);

            return [
                'project' => $this->answers->describe($project),
                'upload' => [
                    'method' => 'PUT',
                    ...$createAddress->toUploadIcon($this->caller->client, $actor instanceof Agent ? $actor : null, $project),
                    'max_bytes' => Project::ICON_MOST_BYTES,
                    'max_pixels' => Project::ICON_MOST_PIXELS,
                ],
            ];
        });
    }
}
