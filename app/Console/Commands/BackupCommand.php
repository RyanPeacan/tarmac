<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Backups\Backups;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

#[Signature('tarmac:backup')]
#[Description('Make an encrypted backup of the board, and remove old ones')]
class BackupCommand extends Command
{
    public function handle(Backups $backups): int
    {
        $problem = $backups->problem();

        if ($problem !== null) {
            Log::error("No backup was made. {$problem}");
            $this->components->error($problem);

            return self::FAILURE;
        }

        if ($this->call('backup:run') !== self::SUCCESS) {
            return self::FAILURE;
        }

        return $this->call('backup:clean');
    }
}
