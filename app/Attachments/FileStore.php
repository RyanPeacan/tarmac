<?php

declare(strict_types=1);

namespace App\Attachments;

use App\Enums\FileType;
use App\Exceptions\InvalidFileException;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Where the content of attachments is kept. Tarmac always sends it to people itself, so the disk stays private.
 */
class FileStore
{
    public function disk(): Filesystem
    {
        return Storage::disk(config()->string('tarmac.attachment_disk'));
    }

    /**
     * Checks a file and keeps it. Delete it again if nothing comes to refer to it.
     *
     * @param  resource  $content
     * @return array{path: string, type: FileType, size: int}
     *
     * @throws InvalidFileException
     */
    public function keep($content): array
    {
        $local = tmpfile() ?: throw new RuntimeException('Could not make a temporary file.');
        $localPath = stream_get_meta_data($local)['uri'] ?? '';
        $max = config()->integer('tarmac.attachment_max_mb') * 1024 * 1024;

        // One byte more shows that a file is too large, without reading all of it.
        $size = (int) stream_copy_to_stream($content, $local, $max + 1);
        fflush($local);

        if ($size === 0) {
            throw InvalidFileException::empty();
        }

        if ($size > $max) {
            throw InvalidFileException::tooLarge();
        }

        $type = FileType::of($localPath) ?? throw InvalidFileException::wrongType();
        $path = 'attachments/'.Str::uuid();
        rewind($local);

        if (! $this->disk()->put($path, $local)) {
            throw new RuntimeException('Could not store a file.');
        }

        return ['path' => $path, 'type' => $type, 'size' => $size];
    }

    /**
     * @param  array<string>  $paths
     */
    public function delete(array $paths): void
    {
        if (! $this->disk()->delete($paths)) {
            throw new RuntimeException('Could not delete every stored file.');
        }
    }
}
