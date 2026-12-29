<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Models\Card;
use App\Models\Project;
use DomainException;
use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\JsonResponse;

class InvalidFileException extends DomainException implements ShouldntReport
{
    public static function cardIsFull(): self
    {
        return new self('A card can have '.Card::MOST_PARTS.' attachments at most. Delete some first.');
    }

    public static function noRoom(): self
    {
        return new self('There is no room for this file, because all attachments together have reached the limit. Delete attachments you no longer need, or ask an admin to make room.');
    }

    public static function empty(): self
    {
        return new self('This file is empty.');
    }

    public static function form(): self
    {
        return new self('Send the file itself, not a form. With curl, use -T instead of -F.');
    }

    public static function tooLarge(): self
    {
        return new self('This file is larger than '.config()->integer('tarmac.attachment_max_mb').' MB.');
    }

    public static function wrongType(): self
    {
        return new self('Tarmac can’t keep this type of file. Use a PNG, JPEG, GIF or WebP image, a PDF, a ZIP, an MP4, or text in UTF-8, such as Markdown.');
    }

    public static function wrongIcon(): self
    {
        return new self('Use a PNG, JPEG, GIF or WebP image of at most '.(Project::ICON_MOST_BYTES / 1024).' KB and '.Project::ICON_MOST_PIXELS.' × '.Project::ICON_MOST_PIXELS.' pixels.');
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
    }
}
