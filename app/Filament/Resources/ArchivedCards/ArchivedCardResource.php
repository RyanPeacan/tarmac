<?php

declare(strict_types=1);

namespace App\Filament\Resources\ArchivedCards;

use App\Actions\Cards\RestoreCard;
use App\Filament\Concerns\RunsActions;
use App\Filament\Pages\ShowCard;
use App\Filament\Resources\ArchivedCards\Pages\ListArchivedCards;
use App\Models\Card;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Resources\Resource;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ArchivedCardResource extends Resource
{
    use RunsActions;

    protected static ?string $model = Card::class;

    protected static ?string $slug = 'archive';

    protected static ?string $modelLabel = 'archived card';

    protected static ?string $navigationLabel = 'Archive';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArchiveBox;

    protected static ?int $navigationSort = 3;

    /**
     * @return Builder<Card>
     */
    public static function getEloquentQuery(): Builder
    {
        return Card::query()->whereNotNull('cards.archived_at')->visibleTo(self::actor());
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                ...self::columns(),
                TextColumn::make('archived_at')
                    ->label('Archived')
                    ->since()
                    ->sortable(),
            ])
            ->searchPlaceholder('Search title or key')
            ->defaultSort('archived_at', 'desc')
            ->stackedOnMobile()
            ->paginated([25])
            ->recordUrl(self::cardUrl(...))
            ->emptyStateHeading(fn (ListArchivedCards $livewire): string => filled($livewire->getTableSearch()) ? 'No cards match your search' : 'No archived cards')
            ->recordActions([self::restoreAction()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListArchivedCards::route('/'),
        ];
    }

    public static function cardUrl(Card $card): string
    {
        return ShowCard::getUrl(['cardKey' => $card->key]);
    }

    /**
     * @return list<TextColumn>
     */
    public static function columns(): array
    {
        return [
            TextColumn::make('title')
                ->label('Card')
                ->weight(FontWeight::SemiBold)
                ->description(fn (Card $record): string => $record->key)
                ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereTitleOrKey(trim($search)))
                ->wrap(),
            TextColumn::make('project.name')
                ->label('Project')
                ->placeholder('None')
                ->description(fn (Card $record): ?string => $record->project?->isArchived() ? 'Archived' : null),
            TextColumn::make('list.name')
                ->label('List'),
        ];
    }

    public static function restoreAction(): Action
    {
        return Action::make('restore')
            ->link()
            ->color('gray')
            ->authorize('restore')
            ->action(function (Card $record, RestoreCard $restoreCard): void {
                $card = $restoreCard->handle(self::actor(), $record);
                self::notifyDone("{$card->key} restored to {$card->list->name}");
            });
    }
}
