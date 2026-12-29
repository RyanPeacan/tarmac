<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\Projects\SetProjectIcon;
use App\Attachments\FileResponse;
use App\Models\Project;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Icons for people who are signed in. Agents send theirs to a one-time address instead.
 */
class ProjectIconController
{
    private const int SECONDS_CACHED = 86400;

    public function show(Request $request, #[CurrentUser] User $user, FileResponse $response, int $project): StreamedResponse
    {
        $project = Project::query()->visibleTo($user)->whereNotNull('icon_path')->findOrFail($project);
        $icon = $response->make($request, (string) $project->icon_path, 'icon', $project->icon_type, (int) $project->icon_size);

        return $icon->setPrivate()->setMaxAge(self::SECONDS_CACHED);
    }

    public function store(Request $request, #[CurrentUser] User $user, SetProjectIcon $setIcon, int $project): JsonResponse
    {
        $setIcon->handle(
            $user,
            Project::query()->visibleTo($user)->whereNull('archived_at')->findOrFail($project),
            $request->getContent(true),
        );

        return response()->json(status: JsonResponse::HTTP_CREATED);
    }
}
