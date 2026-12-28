<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Actions\Cards\CreateFileAddress;
use App\Attachments\FileStore;
use App\Mcp\Caller;
use App\Mcp\CardAnswers;
use App\Mcp\Lookup;
use App\Models\Attachment;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('get_attachment')]
#[Title('Get an attachment')]
#[Description('Shows an image of up to 1 MB directly. For any other file, "download" has an address to get it from, such as with: curl -o report.pdf "<url>". No token is needed, so keep the address to yourself. It works once, for 10 minutes.')]
#[IsReadOnly]
#[IsOpenWorld(false)]
class GetAttachment extends Tool
{
    private const int MOST_BYTES_SHOWN = 1024 * 1024;

    /** Models refuse larger images, and the conversation can't go on once one is in it. */
    private const int MOST_PIXELS_SHOWN = 8000;

    public function schema(JsonSchema $schema): array
    {
        return [
            'card' => $schema->string()->description('The key of the card, such as '.config()->string('tarmac.card_prefix').'-42.')->required(),
            'attachment' => $schema->integer()->description('The ID of the attachment, which get_card shows.')->required(),
        ];
    }

    public function handle(Request $request, Caller $caller, Lookup $lookup, CardAnswers $answers, FileStore $files, CreateFileAddress $createAddress): ResponseFactory
    {
        $card = $lookup->card($request->get('card'));
        $attachment = $lookup->part($card->attachments(), $request->get('attachment'), 'attachment');
        $answer = ['attachment' => $answers->attachment($attachment)];
        $image = $this->smallImage($attachment, $files);

        if ($image === null) {
            return Response::structured([...$answer, 'download' => $createAddress->toDownload($caller->client, $attachment)]);
        }

        return Response::make([Response::json($answer), Response::image($image, $attachment->type->value)])->withStructuredContent($answer);
    }

    private function smallImage(Attachment $attachment, FileStore $files): ?string
    {
        if (! $attachment->type->isImage() || $attachment->size > self::MOST_BYTES_SHOWN) {
            return null;
        }

        $image = (string) $files->disk()->get($attachment->path);
        $dimensions = @getimagesizefromstring($image);

        return $dimensions !== false && max($dimensions[0], $dimensions[1]) <= self::MOST_PIXELS_SHOWN ? $image : null;
    }
}
