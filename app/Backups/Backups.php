<?php

declare(strict_types=1);

namespace App\Backups;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use ZipArchive;

/**
 * Where backups are kept, and whether they can be made.
 */
class Backups
{
    private const int MIN_PASSWORD_LENGTH = 20;

    public function areOn(): bool
    {
        return $this->diskName() !== null;
    }

    public function diskName(): ?string
    {
        return config('tarmac.backup_disk');
    }

    public function disk(): Filesystem
    {
        return Storage::disk($this->diskName());
    }

    public function password(): string
    {
        return (string) config('backup.backup.password');
    }

    /**
     * What keeps an encrypted backup from being made. The package would make one without encryption.
     */
    public function problem(): ?string
    {
        return match (true) {
            ! in_array($this->diskName(), ['local', 's3'], true) => 'Set TARMAC_BACKUP_DISK in .env to "local" or "s3".',
            strlen($this->password()) < self::MIN_PASSWORD_LENGTH => 'Set TARMAC_BACKUP_PASSWORD in .env to at least '.self::MIN_PASSWORD_LENGTH.' characters. "openssl rand -hex 32" makes one.',
            ! ZipArchive::isEncryptionMethodSupported(ZipArchive::EM_AES_256) => 'PHP\'s zip extension can\'t encrypt here. Install one built with libzip 1.2 or newer.',
            default => null,
        };
    }

    /**
     * Leaves out dates in the future, or a renamed old backup would stay the newest.
     */
    public function newest(): ?string
    {
        $names = array_filter($this->disk()->files(config()->string('backup.backup.name')), fn (string $path): bool => $this->madeAt($path)?->lte(now()->addMinute()) === true);

        return $names === [] ? null : max($names);
    }

    public function madeAt(string $path): ?Carbon
    {
        $name = Str::before(basename($path), '.zip');

        return Carbon::hasFormat($name, 'Y-m-d-H-i-s') ? Carbon::createFromFormat('Y-m-d-H-i-s', $name) : null;
    }
}
