<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\Cards\AddAttachment;
use App\Attachments\FileResponse;
use App\Models\Attachment;
use App\Models\Card;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Files for people who are signed in. Agents use one-time addresses instead.
 */
class AttachmentController
{
    public function show(Request $request, #[CurrentUser] User $user, FileResponse $response, int $attachment): StreamedResponse
    {
        $attachment = Attachment::query()->visibleTo($user)->findOrFail($attachment);

        return $response->make($request, $attachment->path, $attachment->name, $attachment->type, $attachment->size);
    }

    public function store(Request $request, #[CurrentUser] User $user, AddAttachment $addAttachment, string $cardKey): JsonResponse
    {
        $card = Card::withTrashed()->visibleTo($user)->whereCardKey($cardKey)->firstOrFail();
        $name = $request->validate(['name' => ['required', 'string', 'max:'.Attachment::LONGEST_NAME]])['name'];

        $addAttachment->handle($user, $card, $name, $request->getContent(true));

        return response()->json(status: JsonResponse::HTTP_CREATED);
    }
}
