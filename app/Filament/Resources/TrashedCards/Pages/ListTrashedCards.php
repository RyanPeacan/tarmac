<?php

declare(strict_types=1);

namespace App\Filament\Resources\TrashedCards\Pages;

use App\Actions\Cards\PurgeTrash;
use App\Filament\Resources\TrashedCards\TrashedCardResource;
use Filament\Resources\Pages\ListRecords;

class ListTrashedCards extends ListRecords
{
    protected static string $resource = TrashedCardResource::class;

    protected static ?string $title = 'Trash';

    public function getSubheading(): string
    {
        return 'Deleted cards stay here for '.PurgeTrash::DAYS_KEPT.' days, then they are gone for good.';
    }
}
