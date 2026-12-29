<?php

declare(strict_types=1);

namespace App\Attachments;

use App\Enums\FileType;
use App\Exceptions\InvalidFileException;
use App\Models\Project;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Where the content of attachments and project icons is kept. Tarmac always sends it to people itself, so the disk stays private.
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
        $max = config()->integer('tarmac.attachment_max_mb') * 1024 * 1024;
        ['file' => $local, 'path' => $localPath, 'size' => $size] = $this->copy($content, $max);

        if ($size === 0) {
            throw InvalidFileException::empty();
        }

        if ($size > $max) {
            throw InvalidFileException::tooLarge();
        }

        return $this->store($local, FileType::of($localPath) ?? throw InvalidFileException::wrongType(), $size);
    }

    /**
     * As keep(), but only for an image that is small enough to be a project's icon.
     *
     * @param  resource  $content
     * @return array{path: string, type: FileType, size: int}
     *
     * @throws InvalidFileException
     */
    public function keepIcon($content): array
    {
        ['file' => $local, 'path' => $localPath, 'size' => $size] = $this->copy($content, Project::ICON_MOST_BYTES);
        $type = $size > Project::ICON_MOST_BYTES ? null : FileType::of($localPath);

        if ($type === null || ! $type->isImage()) {
            throw InvalidFileException::wrongIcon();
        }

        [$width, $height] = @getimagesize($localPath) ?: throw InvalidFileException::wrongIcon();

        if (min($width, $height) < 1 || max($width, $height) > Project::ICON_MOST_PIXELS) {
            throw InvalidFileException::wrongIcon();
        }

        return $this->store($local, $type, $size);
    }

    /**
     * @param  resource  $content
     * @return array{file: resource, path: string, size: int} The size is more than the maximum when the file is.
     */
    private function copy($content, int $max): array
    {
        $local = tmpfile() ?: throw new RuntimeException('Could not make a temporary file.');

        // One byte more shows that a file is too large, without reading all of it.
        $size = (int) stream_copy_to_stream($content, $local, $max + 1);
        fflush($local);

        return ['file' => $local, 'path' => stream_get_meta_data($local)['uri'] ?? '', 'size' => $size];
    }

    /**
     * @param  resource  $local
     * @return array{path: string, type: FileType, size: int}
     */
    private function store($local, FileType $type, int $size): array
    {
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
