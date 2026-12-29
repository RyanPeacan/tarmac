<?php

declare(strict_types=1);

namespace App\Filament\Resources\Projects;

use App\Actions\Board\BoardTransaction;
use App\Actions\Projects\ArchiveProject;
use App\Actions\Projects\MoveProjectLink;
use App\Actions\Projects\RemoveProjectLink;
use App\Actions\Projects\RestoreProject;
use App\Actions\Projects\UpdateProject;
use App\Exceptions\InvalidFileException;
use App\Exceptions\InvalidRepoException;
use App\Filament\Concerns\IsFoundByName;
use App\Filament\Concerns\RunsActions;
use App\Filament\Forms\ColorPicker;
use App\Filament\Pages\Board;
use App\Filament\Resources\Projects\Pages\ListProjects;
use App\Models\Project;
use App\Models\ProjectLink;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class ProjectResource extends Resource
{
    use IsFoundByName {
        getGlobalSearchResultUrl as private searchedPageUrl;
    }
    use RunsActions;

    private const string REMOVE_LINK = 'remove';

    protected static ?string $model = Project::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedFolder;

    protected static ?int $navigationSort = 1;

    protected static ?int $globalSearchSort = 1;

    /**
     * @return Builder<Project>
     */
    public static function getEloquentQuery(): Builder
    {
        return Project::query()->visibleTo(self::actor())->with('links');
    }

    /**
     * @return list<string>
     */
    public static function getGloballySearchableAttributes(): array
    {
        return ['name', 'repo'];
    }

    /**
     * @param  Builder<covariant Model>  $query
     */
    public static function modifyGlobalSearchQuery(Builder $query, string $search): void
    {
        $query->orderByRaw('projects.archived_at is not null')->orderBy('name');
    }

    /**
     * @param  Project  $record
     */
    public static function getGlobalSearchResultUrl(Model $record): string
    {
        return $record->isArchived() ? self::searchedPageUrl($record) : Board::getUrl(['project' => $record->id]);
    }

    /**
     * @param  Project  $record
     * @return array<string, string>
     */
    public static function getGlobalSearchResultDetails(Model $record): array
    {
        return $record->isArchived() ? ['Status' => 'Archived'] : [];
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label('Project')
                    ->weight(FontWeight::SemiBold)
                    ->description(fn (Project $record): ?string => $record->archived_at === null
                        ? self::describeMachines($record)
                        : 'Archived '.$record->archived_at->diffForHumans())
                    ->icon(fn (Project $record): ?string => $record->iconUrl())
                    ->extraAttributes(fn (Project $record): array => $record->iconUrl() === null
                        ? ['class' => 'has-dot', 'data-color' => $record->color->value]
                        : ['class' => 'has-project-icon'])
                    ->searchable()
                    ->sortable(),
                TextColumn::make('repo')
                    ->label('Repository')
                    ->placeholder('None')
                    ->extraAttributes(['class' => 'is-mono'])
                    ->searchable(),
                TextColumn::make('cards_count')
                    ->label('Cards')
                    ->counts('cards'),
                TextColumn::make('status')
                    ->state(fn (Project $record): string => $record->isArchived() ? 'Archived' : 'Active')
                    ->badge()
                    ->color(fn (Project $record): string => $record->isArchived() ? 'gray' : 'success'),
            ])
            ->searchPlaceholder('Search projects or repos')
            ->defaultSort('name')
            ->stackedOnMobile()
            ->paginated([25])
            ->recordAction(null)
            ->emptyStateHeading('No projects')
            ->recordActions([
                self::editAction(),
                self::restoreAction(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListProjects::route('/'),
        ];
    }

    /**
     * @return list<Component>
     */
    public static function fields(): array
    {
        return [
            TextInput::make('name')
                ->required()
                ->maxLength(255),
            ColorPicker::make(),
            TextInput::make('repo')
                ->label('Repository')
                ->placeholder('github.com/example/app')
                ->maxLength(255)
                ->extraAttributes(['class' => 'is-mono'])
                ->disabled(fn (): bool => self::actor()->projectAccess()->isLimited())
                ->helperText(fn (): ?string => self::actor()->projectAccess()->isLimited() ? 'Only people who see every project can change this.' : null)
                ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                    try {
                        (new Project)->fill(['repo' => is_string($value) ? $value : null]);
                    } catch (InvalidRepoException $exception) {
                        $fail($exception->getMessage());
                    }
                }),
        ];
    }

    private static function describeMachines(Project $project): ?string
    {
        $machines = $project->links->pluck('machine')->unique();

        return $machines->isEmpty() ? null : 'Linked to '.$machines->join(', ', ' and ');
    }

    /**
     * @return array<int|string, string>
     */
    private static function linkChoices(): array
    {
        $projects = self::getEloquentQuery()->whereNull('archived_at')->orderBy('name')->get();
        $names = $projects->countBy('name');

        $choices = $projects->mapWithKeys(fn (Project $project): array => [$project->id => $names[$project->name] === 1
            ? $project->name
            : "{$project->name} (".implode(', ', array_filter([$project->repo ?? self::describeMachines($project), "ID {$project->id}"])).')'])->all();

        return $choices + [self::REMOVE_LINK => 'Remove this link'];
    }

    private static function linkFields(Project $project): Section
    {
        $links = $project->links;
        $choices = $links->isEmpty() ? [] : self::linkChoices();

        return Section::make('The same project in other apps')
            ->description('Move a link to another project, or remove it. A sync leaves a moved link where it is, and adds a removed one again if the app still has the project.')
            ->visible(fn (Get $get): bool => filled($get('links')))
            ->extraAttributes(['class' => 'project-links'])
            ->schema(array_values($links->map(fn (ProjectLink $link): Select => Select::make("links.{$link->id}")
                ->label($link->label())
                ->helperText("ID {$link->app_project_id}")
                ->options($choices)
                ->selectablePlaceholder(false)
                ->visible(fn (Get $get): bool => $get("links.{$link->id}") !== null) // A link that came after the form was opened has no value.
                ->native())->all()));
    }

    private static function iconField(Project $project): View
    {
        return View::make('filament.projects.icon')->viewData([
            'project' => $project,
            'limits' => InvalidFileException::wrongIcon()->getMessage(),
        ]);
    }

    private static function editAction(): Action
    {
        return Action::make('edit')
            ->button()
            ->color('gray')
            ->authorize('update')
            ->visible(fn (Project $record): bool => ! $record->isArchived())
            ->modalHeading('Edit project')
            ->modalDescription(fn (Project $record): string => $record->name)
            ->modalWidth(Width::TwoExtraLarge)
            ->modalSubmitActionLabel('Save changes')
            ->fillForm(fn (Project $record): array => [
                ...$record->only(['name', 'color', 'repo']),
                'repo_before' => $record->repo,
                'links' => $record->links->mapWithKeys(fn (ProjectLink $link): array => [$link->id => $record->id])->all(),
            ])
            ->schema(fn (Project $record): array => [...self::fields(), self::iconField($record), Hidden::make('repo_before'), self::linkFields($record)])
            ->extraModalFooterActions([self::archiveAction()])
            ->action(function (Project $record, array $data, BoardTransaction $board, UpdateProject $updateProject, MoveProjectLink $moveLink, RemoveProjectLink $removeLink): void {
                $board->run(function () use ($record, $data, $updateProject, $moveLink, $removeLink): void {
                    // A sync can fill in the repo while the form is open. A disabled field sends nothing.
                    $isRepoChanged = array_key_exists('repo', $data) && (string) $data['repo'] !== (string) $data['repo_before'];
                    $repo = $isRepoChanged ? $data['repo'] : Project::query()->findOrFail($record->id)->repo;
                    $updateProject->handle(self::actor(), $record, $data['name'], $data['color'], $repo);

                    foreach ($record->links()->findMany(array_keys($data['links'] ?? [])) as $link) {
                        $choice = $data['links'][$link->id];

                        if ($choice === self::REMOVE_LINK) {
                            $removeLink->handle(self::actor(), $link);
                        } elseif ((int) $choice !== $record->id) {
                            $moveLink->handle(self::actor(), $link, Project::query()->findOrFail((int) $choice));
                        }
                    }
                });
                self::notifyDone('Project saved');
            });
    }

    private static function archiveAction(): Action
    {
        return Action::make('archive')
            ->label('Archive project')
            ->color('danger')
            ->outlined()
            ->authorize('archive')
            ->requiresConfirmation()
            ->modalHeading(fn (Project $record): string => "Archive {$record->name}?")
            ->modalDescription('Its cards leave the board until you restore it, and any agents working on them lose their claims.')
            ->modalSubmitActionLabel('Archive')
            ->cancelParentActions()
            ->action(function (Project $record, ArchiveProject $archiveProject): void {
                $archiveProject->handle(self::actor(), $record);
                self::notifyDone("{$record->name} archived");
            });
    }

    private static function restoreAction(): Action
    {
        return Action::make('restore')
            ->link()
            ->color('gray')
            ->authorize('restore')
            ->action(function (Project $record, RestoreProject $restoreProject): void {
                $restoreProject->handle(self::actor(), $record);
                self::notifyDone("{$record->name} restored");
            });
    }
}
