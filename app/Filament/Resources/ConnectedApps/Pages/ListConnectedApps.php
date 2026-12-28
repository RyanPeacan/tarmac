<?php

declare(strict_types=1);

namespace App\Filament\Resources\ConnectedApps\Pages;

use App\Filament\Resources\ConnectedApps\ConnectedAppResource;
use Filament\Resources\Pages\ListRecords;

class ListConnectedApps extends ListRecords
{
    protected static string $resource = ConnectedAppResource::class;

    protected static ?string $title = 'Connected apps';

    protected ?string $subheading = 'Apps that can use Tarmac as you.';
}
