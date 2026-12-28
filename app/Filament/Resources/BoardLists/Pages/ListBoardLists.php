<?php

declare(strict_types=1);

namespace App\Filament\Resources\BoardLists\Pages;

use App\Actions\Lists\CreateList;
use App\Filament\Resources\BoardLists\BoardListResource;
use App\Models\BoardList;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;

class ListBoardLists extends ListRecords
{
    protected static string $resource = BoardListResource::class;

    protected ?string $subheading = 'The columns of the board, from left to right.';

    protected Width|string|null $maxContentWidth = Width::FourExtraLarge;

    /**
     * @param  array<int|string>  $order
     */
    public function reorderTable(array $order, int|string|null $draggedRecordKey = null): void
    {
        BoardListResource::reorder(array_map(intval(...), array_values($order)));
        $this->flushCachedTableRecords();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('create')
                ->label('New list')
                ->icon(Heroicon::Plus)
                ->authorize('create', BoardList::class)
                ->modalWidth(Width::Large)
                ->modalSubmitActionLabel('Create list')
                ->schema(BoardListResource::fields())
                ->action(function (array $data, CreateList $createList): void {
                    $createList->handle(BoardListResource::actor(), $data['name'], $data['color'], $data['is_finished']);
                    BoardListResource::notifyDone('List created');
                }),
        ];
    }
}
