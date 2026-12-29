<?php

declare(strict_types=1);

namespace App\Filament\Resources\Projects\Pages;

use App\Actions\Projects\CreateProject;
use App\Actions\Projects\RemoveProjectIcon;
use App\Filament\Resources\Projects\ProjectResource;
use App\Models\Project;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;

class ListProjects extends ListRecords
{
    protected static string $resource = ProjectResource::class;

    protected ?string $subheading = 'What cards can belong to.';

    public function getTabs(): array
    {
        return [
            'all' => Tab::make()
                ->badge(fn (): int => ProjectResource::getEloquentQuery()->count()),
            'active' => Tab::make()
                ->badge(fn (): int => ProjectResource::getEloquentQuery()->whereNull('archived_at')->count())
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->whereNull('archived_at')),
            'archived' => Tab::make()
                ->badge(fn (): int => ProjectResource::getEloquentQuery()->whereNotNull('archived_at')->count())
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->whereNotNull('archived_at')),
        ];
    }

    public function getFooter(): View
    {
        return view('filament.projects.scripts');
    }

    /**
     * Answers whether it could, because someone else can archive the project while the form is open.
     */
    public function removeIcon(RemoveProjectIcon $removeIcon, int $projectId): bool
    {
        try {
            $removeIcon->handle(ProjectResource::actor(), ProjectResource::getEloquentQuery()->findOrFail($projectId));
        } catch (ModelNotFoundException|AuthorizationException) {
            return false;
        }

        // The open form was given the project before this changed it.
        $edited = $this->getMountedAction()?->getRecord();

        if ($edited instanceof Project) {
            $edited->refresh();
        }

        return true;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('create')
                ->label('New project')
                ->icon(Heroicon::Plus)
                ->authorize('create', Project::class)
                ->modalWidth(Width::TwoExtraLarge)
                ->modalSubmitActionLabel('Create project')
                ->schema(ProjectResource::fields())
                ->action(function (array $data, CreateProject $createProject): void {
                    $createProject->handle(ProjectResource::actor(), $data['name'], $data['color'], $data['repo']);
                    ProjectResource::notifyDone('Project created');
                }),
        ];
    }
}
