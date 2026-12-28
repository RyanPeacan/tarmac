<?php

declare(strict_types=1);

namespace App\Filament\Resources\BoardLists;

use App\Actions\Lists\DeleteList;
use App\Actions\Lists\ReorderLists;
use App\Actions\Lists\UpdateList;
use App\Exceptions\ListNotEmptyException;
use App\Exceptions\ListsChangedException;
use App\Filament\Concerns\IsForAdmins;
use App\Filament\Concerns\RunsActions;
use App\Filament\Forms\ColorPicker;
use App\Filament\Resources\BoardLists\Pages\ListBoardLists;
use App\Models\BoardList;
use App\Models\Card;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Component;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

class BoardListResource extends Resource
{
    use IsForAdmins, RunsActions;

    protected static ?string $model = BoardList::class;

    protected static ?string $slug = 'lists';

    protected static ?string $modelLabel = 'list';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedQueueList;

    protected static ?int $navigationSort = 5;

    /**
     * Everyone sees lists on the board. This screen is for changing them.
     */
    public static function canAccess(): bool
    {
        return Gate::allows('reorder', BoardList::class);
    }

    /**
     * @return Builder<BoardList>
     */
    public static function getEloquentQuery(): Builder
    {
        return BoardList::query()->withCount(['cards' => function (Builder $cards): void {
            /** @var Builder<Card> $cards */
            $cards->onBoard();
        }]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label('List')
                    ->weight(FontWeight::SemiBold)
                    ->extraAttributes(fn (BoardList $record): array => ['class' => 'has-dot', 'data-color' => $record->color->value]),
                TextColumn::make('cards_count')
                    ->label('Cards'),
                TextColumn::make('is_finished')
                    ->label('Behaviour')
                    ->state(fn (BoardList $record): ?string => $record->is_finished ? 'Finished' : null)
                    ->placeholder('None')
                    ->badge()
                    ->color('success'),
            ])
            ->defaultSort(fn (Builder $query): Builder => $query->orderBy('position')->orderBy('id'))
            ->reorderable('position')
            ->reorderRecordsTriggerAction(fn (Action $action, bool $isReordering): Action => $action
                ->button()
                ->label($isReordering ? 'Done' : 'Reorder'))
            ->stackedOnMobile()
            ->paginated(false)
            ->recordAction(null)
            ->emptyStateHeading('No lists')
            ->recordActions([
                self::editAction()->button()->color('gray'),
                ActionGroup::make([
                    self::shiftAction('moveUp', 'Move up', Heroicon::ArrowUp, -1),
                    self::shiftAction('moveDown', 'Move down', Heroicon::ArrowDown, 1),
                    self::deleteAction(),
                ])->tooltip('More actions'),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListBoardLists::route('/'),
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
            Toggle::make('is_finished')
                ->label('Cards here are finished')
                ->helperText('Cards that wait for one of these can go ahead.'),
        ];
    }

    public static function editAction(): Action
    {
        return Action::make('edit')
            ->authorize('update')
            ->modalHeading('Edit list')
            ->modalDescription(fn (BoardList $record): string => $record->name)
            ->modalWidth(Width::Large)
            ->modalSubmitActionLabel('Save list')
            ->fillForm(fn (BoardList $record): array => $record->only(['name', 'color', 'is_finished']))
            ->schema(self::fields())
            ->action(function (BoardList $record, array $data, UpdateList $updateList): void {
                $updateList->handle(self::actor(), $record, $data['name'], $data['color'], $data['is_finished']);
                self::notifyDone('List saved');
            });
    }

    public static function deleteAction(): Action
    {
        return Action::make('delete')
            ->label('Delete list')
            ->icon(Heroicon::OutlinedTrash)
            ->color('danger')
            ->authorize('delete')
            ->requiresConfirmation()
            ->modalHeading(fn (BoardList $record): string => "Delete {$record->name}?")
            ->modalDescription(fn (BoardList $record): string => self::hasCards($record)
                ? 'Its cards move to the list you choose, archived and deleted ones too. Agents working on them lose their claims.'
                : 'It has no cards.')
            ->modalSubmitActionLabel('Delete list')
            ->schema([
                Select::make('destination')
                    ->label('Move its cards to')
                    ->options(fn (BoardList $record): Collection => BoardList::query()->whereKeyNot($record->id)->ordered()->pluck('name', 'id'))
                    ->native()
                    ->visible(fn (BoardList $record): bool => self::hasCards($record))
                    ->required(),
            ])
            ->action(function (BoardList $record, array $data, Action $action, DeleteList $deleteList): void {
                try {
                    $deleteList->handle(self::actor(), $record, BoardList::query()->whereKey($data['destination'] ?? null)->first());
                } catch (ListNotEmptyException $exception) {
                    self::notifyProblem('The list was not deleted', $exception->getMessage());
                    $action->halt();
                }

                self::notifyDone("{$record->name} deleted");
            });
    }

    /**
     * @param  list<int>  $ids  Every list, in the new order.
     */
    public static function reorder(array $ids): void
    {
        try {
            app(ReorderLists::class)->handle(self::actor(), $ids);
        } catch (ListsChangedException) {
            self::notifyProblem('The order was not saved', 'Someone else changed the lists. You now see the latest version.');
        }
    }

    private static function shiftAction(string $name, string $label, Heroicon $icon, int $by): Action
    {
        return Action::make($name)
            ->label($label)
            ->icon($icon)
            ->authorize('update')
            ->action(function (BoardList $record) use ($by): void {
                $ids = BoardList::query()->ordered()->pluck('id')->all();
                $from = (int) array_search($record->id, $ids, true);
                $to = $from + $by;

                if (isset($ids[$to])) {
                    [$ids[$from], $ids[$to]] = [$ids[$to], $ids[$from]];
                    self::reorder(array_values($ids));
                }
            });
    }

    private static function hasCards(BoardList $list): bool
    {
        return $list->cards()->withTrashed()->exists();
    }
}
