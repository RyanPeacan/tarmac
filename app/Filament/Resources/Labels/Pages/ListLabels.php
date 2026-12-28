<?php

declare(strict_types=1);

namespace App\Filament\Resources\Labels\Pages;

use App\Actions\Labels\CreateLabel;
use App\Filament\Resources\Labels\LabelResource;
use App\Models\Label;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;

class ListLabels extends ListRecords
{
    protected static string $resource = LabelResource::class;

    protected ?string $subheading = 'Tags for cards in any list or project.';

    protected Width|string|null $maxContentWidth = Width::FourExtraLarge;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('create')
                ->label('New label')
                ->icon(Heroicon::Plus)
                ->authorize('create', Label::class)
                ->modalWidth(Width::Large)
                ->modalSubmitActionLabel('Create label')
                ->schema(LabelResource::fields())
                ->action(function (array $data, CreateLabel $createLabel): void {
                    LabelResource::explainTakenName(fn () => $createLabel->handle(LabelResource::actor(), $data['name'], $data['color']));
                    LabelResource::notifyDone('Label created');
                }),
        ];
    }
}
