<?php

declare(strict_types=1);

namespace App\Filament\Resources\ArchivedCards\Pages;

use App\Filament\Resources\ArchivedCards\ArchivedCardResource;
use Filament\Resources\Pages\ListRecords;

class ListArchivedCards extends ListRecords
{
    protected static string $resource = ArchivedCardResource::class;

    protected static ?string $title = 'Archive';

    protected ?string $subheading = 'Cards taken off the board. Restore one to bring it back to its list.';
}
