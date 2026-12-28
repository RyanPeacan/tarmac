<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('tarmac:backup')]
#[Description('Make an encrypted backup of the board, and remove old ones')]
class BackupCommand extends Command
{
    public function handle(): int
    {
        // The database is in storage/app/backup-temp for a moment, before it is encrypted.
        $umask = umask(0077);

        try {
            return $this->call('backup:run') === self::SUCCESS ? $this->call('backup:clean') : self::FAILURE;
        } finally {
            umask($umask);
        }
    }
}
