<?php

declare(strict_types=1);

namespace App\Filament\Resources\Projects;

use App\Actions\Projects\ArchiveProject;
use App\Actions\Projects\RestoreProject;
use App\Actions\Projects\UpdateProject;
use App\Exceptions\InvalidRepoException;
use App\Filament\Concerns\RunsActions;
use App\Filament\Forms\ColorPicker;
use App\Filament\Resources\Projects\Pages\ListProjects;
use App\Models\Project;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Component;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ProjectResource extends Resource
{
    use RunsActions;

    protected static ?string $model = Project::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedFolder;

    protected static ?int $navigationSort = 1;

    /**
     * @return Builder<Project>
     */
    public static function getEloquentQuery(): Builder
    {
        return Project::query()->visibleTo(self::actor());
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label('Project')
                    ->weight(FontWeight::SemiBold)
                    ->description(fn (Project $record): ?string => $record->archived_at === null
                        ? null
                        : 'Archived '.$record->archived_at->toFormattedDateString())
                    ->extraAttributes(fn (Project $record): array => ['class' => 'has-dot', 'data-color' => $record->color->value])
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
                ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                    try {
                        (new Project)->fill(['repo' => is_string($value) ? $value : null]);
                    } catch (InvalidRepoException $exception) {
                        $fail($exception->getMessage());
                    }
                }),
        ];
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
            ->fillForm(fn (Project $record): array => $record->only(['name', 'color', 'repo']))
            ->schema(self::fields())
            ->extraModalFooterActions([self::archiveAction()])
            ->action(function (Project $record, array $data, UpdateProject $updateProject): void {
                $updateProject->handle(self::actor(), $record, $data['name'], $data['color'], $data['repo']);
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
