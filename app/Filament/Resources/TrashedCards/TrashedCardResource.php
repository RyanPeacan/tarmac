<?php

declare(strict_types=1);

namespace App\Filament\Resources\TrashedCards;

use App\Actions\Cards\DeleteCardForGood;
use App\Filament\Concerns\IsForAdmins;
use App\Filament\Concerns\RunsActions;
use App\Filament\Resources\ArchivedCards\ArchivedCardResource;
use App\Filament\Resources\TrashedCards\Pages\ListTrashedCards;
use App\Models\Card;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

class TrashedCardResource extends Resource
{
    use IsForAdmins, RunsActions;

    protected static ?string $model = Card::class;

    protected static ?string $slug = 'trash';

    protected static ?string $modelLabel = 'deleted card';

    protected static ?string $navigationLabel = 'Trash';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTrash;

    protected static ?int $navigationSort = 12;

    public static function canAccess(): bool
    {
        return Gate::allows('viewTrash', Card::class);
    }

    /**
     * @return Builder<Card>
     */
    public static function getEloquentQuery(): Builder
    {
        return Card::onlyTrashed()->visibleTo(self::actor());
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                ...ArchivedCardResource::columns(),
                TextColumn::make('deleted_at')
                    ->label('Deleted')
                    ->since()
                    ->description(fn (Card $record): string => 'Gone for good '.trans_choice('{0} today|{1} in :count day|[2,*] in :count days', $record->daysLeftInTrash()))
                    ->sortable(),
            ])
            ->searchPlaceholder('Search title or key')
            ->defaultSort('deleted_at', 'desc')
            ->stackedOnMobile()
            ->paginated([25])
            ->recordUrl(ArchivedCardResource::cardUrl(...))
            ->emptyStateHeading(fn (ListTrashedCards $livewire): string => filled($livewire->getTableSearch()) ? 'No cards match your search' : 'The trash is empty')
            ->recordActions([
                ArchivedCardResource::restoreAction(),
                self::deleteForGoodAction(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListTrashedCards::route('/'),
        ];
    }

    private static function deleteForGoodAction(): Action
    {
        return Action::make('deleteForGood')
            ->label('Delete for good')
            ->link()
            ->color('gray')
            ->authorize('forceDelete')
            ->requiresConfirmation()
            ->modalHeading(fn (Card $record): string => "Delete {$record->key} for good?")
            ->modalDescription('Its comments, checklist and links go with it. This can’t be undone.')
            ->modalSubmitAction(fn (Action $action): Action => $action->label('Delete for good')->color('danger'))
            ->action(function (Card $record, DeleteCardForGood $deleteCard): void {
                $deleteCard->handle(self::actor(), $record);
                self::notifyDone("{$record->key} deleted for good");
            });
    }
}
