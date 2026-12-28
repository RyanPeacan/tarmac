<?php

declare(strict_types=1);

namespace App\Backups;

use App\Exceptions\BackupRefusedException;
use App\Exceptions\RestoreFailedException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Spatie\Backup\Tasks\Backup\Manifest;
use ZipArchive;

/**
 * The signed list of what is in a backup. ZIP encrypts what is in each file but not its name, so without
 * this list anyone who can write to the disk could turn an attachment into the database.
 */
class Contents
{
    private const string FILE = 'contents.txt';

    public function __construct(private Backups $backups) {}

    /**
     * Adds the list to a backup that is about to be zipped.
     */
    public function addTo(Manifest $manifest): void
    {
        $hashes = [];

        foreach ($manifest->files() as $path) {
            $name = Str::afterLast(dirname($path), '/').'/'.basename($path);

            if (! self::isDump($name) && ! self::isAttachment($name)) {
                continue;
            }

            if (self::isDump($name)) {
                $this->checkDump($path);
            }

            $hashes[$name] = hash_file('sha256', $path) ?: throw new BackupRefusedException("Can't read {$name}.");
        }

        if (count(array_filter(array_keys($hashes), self::isDump(...))) !== 1) {
            throw new BackupRefusedException('There is no database in this backup.');
        }

        $list = json_encode(['made_at' => now()->getTimestamp(), 'files' => $hashes], JSON_THROW_ON_ERROR);
        $file = dirname($manifest->path()).'/'.self::FILE;

        if (file_put_contents($file, $this->sign($list)."\n".$list) === false) {
            throw new BackupRefusedException("Can't write to storage/app/backup-temp.");
        }

        $manifest->addFiles($file);
    }

    /**
     * @return array{made_at: Carbon, dump: string, attachments: list<string>, hashes: array<string, string>}
     *
     * @throws RestoreFailedException
     */
    public function of(ZipArchive $zip): array
    {
        if ($zip->locateName(self::FILE) === false) {
            throw new RestoreFailedException('This isn\'t a backup that Tarmac made.');
        }

        $content = @$zip->getFromName(self::FILE);

        if ($content === false) {
            throw new RestoreFailedException('This backup can\'t be read. The password is wrong, or the file is damaged.');
        }

        [$signature, $list] = [...explode("\n", $content, 2), ''];

        if (! hash_equals($this->sign($list), $signature)) {
            throw new RestoreFailedException('This backup was changed after it was made, or it wasn\'t made with this password.');
        }

        $list = json_decode($list, true, flags: JSON_THROW_ON_ERROR);
        $dump = '';
        $attachments = [];

        foreach (array_keys($list['files']) as $name) {
            self::isDump((string) $name) ? $dump = (string) $name : $attachments[] = (string) $name;
        }

        return [
            'made_at' => Carbon::createFromTimestamp($list['made_at']),
            'dump' => $dump,
            'attachments' => $attachments,
            'hashes' => $list['files'],
        ];
    }

    private static function isDump(string $name): bool
    {
        return preg_match('~^db-dumps/[\w.-]+\.sql$~D', $name) === 1;
    }

    private static function isAttachment(string $name): bool
    {
        return preg_match('~^attachments/[0-9a-f-]{36}$~D', $name) === 1;
    }

    /**
     * When sqlite3 can't read the whole database, it says so in the dump but not in its exit code.
     */
    private function checkDump(string $path): void
    {
        if (! str_starts_with(basename($path), 'sqlite-')) {
            return;
        }

        $end = (string) file_get_contents($path, offset: max(0, (int) filesize($path) - 100));

        if (! str_ends_with(rtrim($end), 'COMMIT;')) {
            throw new BackupRefusedException('SQLite couldn\'t read the whole database. It was busy, or the file is damaged. To check, run: sqlite3 <file> "PRAGMA integrity_check"');
        }
    }

    private function sign(string $list): string
    {
        return hash_hmac('sha256', $list, hash_hkdf('sha256', $this->backups->password(), 32, 'tarmac backup contents'));
    }
}
