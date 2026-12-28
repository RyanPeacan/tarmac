<?php

declare(strict_types=1);

namespace App\Backups;

use App\Attachments\FileStore;
use App\Exceptions\RestoreFailedException;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\Process\Exception\ProcessFailedException;
use ZipArchive;

class RestoreBackup
{
    public function __construct(private Backups $backups, private FileStore $files) {}

    /**
     * Fills an empty database, and puts the attachments back.
     *
     * @param  string|null  $path  A file on this server. Without it, the newest backup on the disk they go to.
     * @return int The number of attachments.
     *
     * @throws RestoreFailedException
     */
    public function handle(?string $path = null): int
    {
        if ($this->backups->password() === '') {
            throw new RestoreFailedException('Set TARMAC_BACKUP_PASSWORD in .env to the password the backup was made with.');
        }

        if (Schema::getTables(Schema::getCurrentSchemaListing()) !== []) {
            throw new RestoreFailedException('The database isn\'t empty. A backup only goes into an empty one, so nothing is overwritten.');
        }

        $folder = storage_path('app/restore-temp/'.Str::random());
        File::ensureDirectoryExists($folder, 0700);

        try {
            return $this->restore($path ?? $this->download($folder), $folder);
        } finally {
            File::deleteDirectory($folder);
        }
    }

    private function restore(string $path, string $folder): int
    {
        $zip = new ZipArchive;

        if (! is_file($path) || $zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new RestoreFailedException("Can't open {$path} as a backup.");
        }

        try {
            $zip->setPassword($this->backups->password());
            ['dump' => $dump, 'attachments' => $attachments] = $this->contents($zip);
            $this->extract($zip, $dump, $folder);

            // The database comes last, so that it is still empty when a file goes wrong.
            foreach ($attachments as $attachment) {
                $this->extract($zip, $attachment, $folder);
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

        return count($attachments);
    }

    /**
     * @return array{dump: string, attachments: list<string>}
     */
    private function contents(ZipArchive $zip): array
    {
        $dumps = [];
        $attachments = [];

        for ($index = 0; $index < $zip->numFiles; $index++) {
            $entry = $zip->statIndex($index) ?: throw new RestoreFailedException('This backup is damaged.');

            if (str_ends_with($entry['name'], '/')) {
                continue;
            }

            // Anyone who can write to the disk could have put another archive there.
            if ($entry['encryption_method'] !== ZipArchive::EM_AES_256) {
                throw new RestoreFailedException('This file isn\'t encrypted the way Tarmac does it, so it may not be a real backup.');
            }

            match (true) {
                preg_match('~^db-dumps/[\w.-]+\.sql$~D', $entry['name']) === 1 => $dumps[] = $entry['name'],
                preg_match('~^attachments/[0-9a-f-]{36}$~D', $entry['name']) === 1 => $attachments[] = $entry['name'],
                default => throw new RestoreFailedException("This backup holds a file that Tarmac doesn't know: {$entry['name']}"),
            };
        }

        if (count($dumps) !== 1) {
            throw new RestoreFailedException('This file doesn\'t hold a backup of one database.');
        }

        $driver = DB::connection()->getDriverName();

        if (! str_starts_with($dumps[0], "db-dumps/{$driver}-")) {
            throw new RestoreFailedException("This backup comes from another kind of database. DB_CONNECTION is {$driver} here.");
        }

        return ['dump' => $dumps[0], 'attachments' => $attachments];
    }

    private function load(string $dump): void
    {
        $connection = DB::connection();

        match (true) {
            $connection instanceof MySqlConnection, $connection instanceof SQLiteConnection => $connection->getSchemaState()->load($dump),
            default => throw new RestoreFailedException('Tarmac works with mysql or sqlite.'),
        };
    }

    private function extract(ZipArchive $zip, string $name, string $folder): void
    {
        if (! @$zip->extractTo($folder, $name)) {
            throw new RestoreFailedException('This backup can\'t be read. The password is wrong, or the file is damaged.');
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
