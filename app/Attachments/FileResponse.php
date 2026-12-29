<?php

declare(strict_types=1);

namespace App\Attachments;

use App\Enums\FileType;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Sends the content of a stored file in a way that a browser never runs it.
 */
class FileResponse
{
    private const string POLICY = "default-src 'none'; style-src 'unsafe-inline'; sandbox";

    public function __construct(private FileStore $files) {}

    public function make(Request $request, string $path, string $name, FileType $type, int $size): StreamedResponse
    {
        /** @var FilesystemAdapter $disk */
        $disk = $this->files->disk();
        abort_unless($disk->exists($path), Response::HTTP_NOT_FOUND);

        $request->attributes->set(SecurityHeaders::POLICY, self::POLICY);

        return $disk->response($path, $name, [
            'Content-Type' => $type->value,
            'Content-Length' => (string) $size,
        ], $type->isImage() ? 'inline' : 'attachment');
    }
}
