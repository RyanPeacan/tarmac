<?php

declare(strict_types=1);

namespace App\Backups;

use App\Attachments\FileStore;
use App\Exceptions\RestoreFailedException;
use Illuminate\Database\MySqlConnection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Process;
use ZipArchive;

class RestoreBackup
{
    public function __construct(private Backups $backups, private Contents $contents, private FileStore $files) {}

    /**
     * Fills an empty database, and puts the attachments back.
     *
     * @param  string|null  $path  A file on this server. Without it, the newest backup on the disk they go to.
     * @return array{made_at: Carbon, attachments: int}
     *
     * @throws RestoreFailedException
     */
    public function handle(?string $path = null): array
    {
        if ($this->backups->password() === '') {
            throw new RestoreFailedException('Set TARMAC_BACKUP_PASSWORD in .env to the password the backup was made with.');
        }

        if (Schema::getTables(Schema::getCurrentSchemaListing()) !== []) {
            throw new RestoreFailedException('The database isn\'t empty. A backup only goes into an empty one, so nothing is overwritten.');
        }

        // What a restore that was killed left behind isn't encrypted.
        $folder = storage_path('app/restore-temp');
        File::deleteDirectory($folder);
        File::ensureDirectoryExists($folder, 0700);

        try {
            return $this->restore($path ?? $this->download($folder), $folder);
        } finally {
            File::deleteDirectory($folder);
        }
    }

    /**
     * @return array{made_at: Carbon, attachments: int}
     */
    private function restore(string $path, string $folder): array
    {
        $zip = new ZipArchive;

        if (! is_file($path) || $zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new RestoreFailedException("Can't open {$path} as a backup.");
        }

        try {
            $zip->setPassword($this->backups->password());
            ['made_at' => $madeAt, 'dump' => $dump, 'attachments' => $attachments, 'hashes' => $hashes] = $this->contents->of($zip);
            $driver = DB::connection()->getDriverName();

            if (! str_starts_with($dump, "db-dumps/{$driver}-")) {
                throw new RestoreFailedException("This backup comes from another kind of database. DB_CONNECTION is {$driver} here.");
            }

            $this->extract($zip, $dump, $hashes[$dump], $folder);

            // The database comes last, so that it is still empty when a file goes wrong.
            foreach ($attachments as $attachment) {
                $this->extract($zip, $attachment, $hashes[$attachment], $folder);
                $this->putBack($attachment, $folder);
            }
        } finally {
            $zip->close();
        }

        try {
            $this->load("{$folder}/{$dump}");
        } catch (ProcessFailedException $exception) {
            throw new RestoreFailedException('The database could not be filled. Empty it before you try again. '.trim($exception->getProcess()->getErrorOutput()), previous: $exception);
        }

        return ['made_at' => $madeAt, 'attachments' => count($attachments)];
    }

    private function load(string $dump): void
    {
        $connection = DB::connection();

        if ($connection instanceof MySqlConnection) {
            $connection->getSchemaState()->load($dump);

            return;
        }

        // Laravel would stop this after a minute, and go on after an error.
        $process = new Process(['sqlite3', '-bail', $connection->getDatabaseName()], input: fopen($dump, 'r'), timeout: null);
        $process->mustRun();
    }

    private function extract(ZipArchive $zip, string $name, string $hash, string $folder): void
    {
        if (! @$zip->extractTo($folder, $name) || ! hash_equals($hash, (string) hash_file('sha256', "{$folder}/{$name}"))) {
            throw new RestoreFailedException('This backup was changed after it was made, or the file is damaged.');
        }
    }

    private function putBack(string $attachment, string $folder): void
    {
        $file = fopen("{$folder}/{$attachment}", 'r');

        if ($file === false || ! $this->files->disk()->put($attachment, $file)) {
            throw new RestoreFailedException('An attachment could not be stored. Check TARMAC_ATTACHMENT_DISK, and that storage/ is writable.');
        }

        File::delete("{$folder}/{$attachment}");
    }

    private function download(string $folder): string
    {
        if (! $this->backups->areOn()) {
            throw new RestoreFailedException('Name the file to restore, or set TARMAC_BACKUP_DISK in .env to use the newest backup there.');
        }

        $newest = $this->backups->newest() ?? throw new RestoreFailedException('There is no backup on the disk that TARMAC_BACKUP_DISK names.');
        $content = $this->backups->disk()->readStream($newest);

        if ($content === null || ! file_put_contents("{$folder}/backup.zip", $content)) {
            throw new RestoreFailedException("Can't read {$newest}.");
        }

        return "{$folder}/backup.zip";
    }
}
