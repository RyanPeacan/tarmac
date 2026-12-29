<?php

declare(strict_types=1);

namespace App\Actions\Projects;

use App\Actions\Activity\RecordActivity;
use App\Attachments\FileStore;
use App\Enums\ActivityEvent;
use App\Enums\FileType;
use App\Exceptions\FileAddressGoneException;
use App\Exceptions\InvalidFileException;
use App\Jobs\DeleteStoredFiles;
use App\Models\Agent;
use App\Models\FileAddress;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Throwable;

class SetProjectIcon
{
    public function __construct(private RecordActivity $recordActivity, private FileStore $files) {}

    /**
     * @param  resource  $content
     * @param  FileAddress|null  $address  The one-time address it was sent to, which this uses up.
     *
     * @throws InvalidFileException
     * @throws FileAddressGoneException
     */
    public function handle(User|Agent $actor, Project $project, $content, ?FileAddress $address = null): Project
    {
        Gate::forUser($actor)->authorize('update', $project);

        $file = $this->files->keepIcon($content);

        try {
            [$project, $previousPath] = DB::transaction(fn (): array => $this->replace($actor, $project, $file, $address));
        } catch (Throwable $exception) {
            rescue(fn () => $this->files->delete([$file['path']]));

            throw $exception;
        }

        // Outside the try, because a queue that fails here must not cost the project its new icon.
        if ($previousPath !== null) {
            DeleteStoredFiles::dispatch([$previousPath]);
        }

        return $project;
    }

    /**
     * @param  array{path: string, type: FileType, size: int}  $file
     * @return array{Project, string|null} The project, and where its previous icon is stored.
     */
    private function replace(User|Agent $actor, Project $project, array $file, ?FileAddress $address): array
    {
        $project = Project::query()->whereNull('archived_at')->lockForUpdate()->findOrFail($project->id);

        if ($address !== null) {
            $actor = $address->actor() ?? throw new FileAddressGoneException;
        }

        Gate::forUser($actor)->authorize('update', $project);

        if ($address?->markUsed() === false) {
            throw new FileAddressGoneException;
        }

        $previousPath = $project->icon_path;
        $project->forceFill(['icon_path' => $file['path'], 'icon_type' => $file['type'], 'icon_size' => $file['size']])->save();

        $this->recordActivity->handle(ActivityEvent::ProjectEdited, $project, $actor, [
            'changed' => 'icon',
            'previous_name' => $project->name,
        ]);

        return [$project, $previousPath];
    }
}
