<?php

declare(strict_types=1);

namespace App\Enums;

use finfo;

/**
 * The types of file a card can hold. The value is what a browser is told.
 */
enum FileType: string
{
    case Png = 'image/png';
    case Jpeg = 'image/jpeg';
    case Gif = 'image/gif';
    case Webp = 'image/webp';
    case Pdf = 'application/pdf';
    case Zip = 'application/zip';
    case Mp4 = 'video/mp4';
    case Text = 'text/plain';

    private const int CHUNK = 1024 * 1024;

    /**
     * Looks at the content only. HTML, SVG and source code are text, because a browser would run them as anything else.
     */
    public static function of(string $path): ?self
    {
        $found = (string) (new finfo(FILEINFO_MIME_TYPE))->file($path);
        $type = in_array($found, ['audio/mp4', 'video/x-m4v'], true) ? self::Mp4 : self::tryFrom($found);

        return match (true) {
            $type === null, $type === self::Text => self::isText($path) ? self::Text : null,
            $type->isImage() => @getimagesize($path) === false ? null : $type,
            $type === self::Pdf && ! self::startsAsPdf($path) && self::isText($path) => self::Text,
            default => $type,
        };
    }

    public function isImage(): bool
    {
        return in_array($this, [self::Png, self::Jpeg, self::Gif, self::Webp], true);
    }

    public function label(): string
    {
        return match ($this) {
            self::Png => 'PNG image',
            self::Jpeg => 'JPEG image',
            self::Gif => 'GIF image',
            self::Webp => 'WebP image',
            self::Pdf => 'PDF document',
            self::Zip => 'ZIP archive',
            self::Mp4 => 'MP4 video',
            self::Text => 'Text file',
        };
    }

    /**
     * Text that mentions this further on is reported as a PDF, but so is a PDF with a blank line before it.
     */
    private static function startsAsPdf(string $path): bool
    {
        return file_get_contents($path, length: 5) === '%PDF-';
    }

    private static function isText(string $path): bool
    {
        $file = fopen($path, 'rb');

        if ($file === false) {
            return false;
        }

        $rest = '';

        while (! feof($file)) {
            $chunk = $rest.fread($file, self::CHUNK);
            // A chunk can end halfway through a character.
            $rest = preg_match('/[\xC0-\xFF][\x80-\xBF]{0,2}$/D', $chunk, $matches) === 1 ? $matches[0] : '';
            $whole = substr($chunk, 0, strlen($chunk) - strlen($rest));

            if (str_contains($whole, "\0") || ! mb_check_encoding($whole, 'UTF-8')) {
                fclose($file);

                return false;
            }
        }

        fclose($file);

        return mb_check_encoding($rest, 'UTF-8');
    }
}
