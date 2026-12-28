<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Backups\RestoreBackup;
use App\Exceptions\RestoreFailedException;
use App\Models\User;
use App\Models\Webhook;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Contracts\Encryption\DecryptException;

#[Signature('tarmac:restore {file? : A backup on this server. Without it, the newest one on the disk that backups go to}')]
#[Description('Restore a backup into an empty database')]
class RestoreCommand extends Command
{
    public function handle(RestoreBackup $restoreBackup): int
    {
        try {
            ['made_at' => $madeAt, 'attachments' => $attachments] = $restoreBackup->handle($this->argument('file'));
        } catch (RestoreFailedException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->components->info("Restored the backup from {$madeAt->toDateTimeString()} UTC. Attachments put back: {$attachments}");

        // The backup can come from an older version than the code.
        if ($this->call('migrate', ['--force' => true]) !== self::SUCCESS) {
            return self::FAILURE;
        }

        if (! $this->canReadSecrets()) {
            $this->components->error('APP_KEY isn\'t the one the backup was made with, so nobody can sign in and webhooks can\'t be sent. Put the old key in .env. You don\'t need to restore again.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function canReadSecrets(): bool
    {
        try {
            User::query()->whereNotNull('app_authentication_secret')->first()?->app_authentication_secret;
            Webhook::query()->first()?->secret;
        } catch (DecryptException) {
            return false;
        }

        return true;
    }
}
