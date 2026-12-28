<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Cards\PurgeTrash;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('tarmac:purge-trash')]
#[Description('Remove cards that have been in the trash for 30 days')]
class PurgeTrashCommand extends Command
{
    public function handle(PurgeTrash $purgeTrash): int
    {
        $this->components->info("Cards removed: {$purgeTrash->handle()}");

        return self::SUCCESS;
    }
}
