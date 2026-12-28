<?php

declare(strict_types=1);

namespace App\Attachments;

use App\Http\Middleware\SecurityHeaders;
use App\Models\Attachment;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Sends the content of an attachment in a way that a browser never runs it.
 */
class FileResponse
{
    private const string POLICY = "default-src 'none'; style-src 'unsafe-inline'; sandbox";

    public function __construct(private FileStore $files) {}

    public function make(Request $request, Attachment $attachment): StreamedResponse
    {
        /** @var FilesystemAdapter $disk */
        $disk = $this->files->disk();
        abort_unless($disk->exists($attachment->path), Response::HTTP_NOT_FOUND);

        $request->attributes->set(SecurityHeaders::POLICY, self::POLICY);

        return $disk->response($attachment->path, $attachment->name, [
            'Content-Type' => $attachment->type->value,
            'Content-Length' => (string) $attachment->size,
        ], $attachment->type->isImage() ? 'inline' : 'attachment');
    }
}
