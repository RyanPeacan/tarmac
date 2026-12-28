<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\Cards\AddAttachment;
use App\Attachments\FileResponse;
use App\Exceptions\FileAddressGoneException;
use App\Mcp\CardAnswers;
use App\Models\Attachment;
use App\Models\Card;
use App\Models\FileAddress;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The one-time addresses that start_upload and get_attachment give out.
 */
class FileAddressController
{
    public function show(Request $request, FileResponse $response, string $secret): StreamedResponse
    {
        // Laravel answers HEAD here too, which would use the address up without sending anything.
        abort_if($request->isMethod('HEAD'), JsonResponse::HTTP_METHOD_NOT_ALLOWED);

        $address = FileAddress::usable($secret)->whereNotNull('attachment_id')->first();
        $caller = $address?->caller() ?? throw new FileAddressGoneException;
        $attachment = Attachment::query()->visibleTo($caller->client)->find($address->attachment_id) ?? throw new FileAddressGoneException;
        $file = $response->make($request, $attachment);

        return $address->markUsed() ? $file : throw new FileAddressGoneException;
    }

    public function store(Request $request, AddAttachment $addAttachment, string $secret): JsonResponse
    {
        $address = FileAddress::usable($secret)->whereNull('attachment_id')->first();
        $caller = $address?->caller() ?? throw new FileAddressGoneException;
        $card = Card::withTrashed()->visibleTo($caller->client)->find($address->card_id) ?? throw new FileAddressGoneException;

        try {
            $actor = $caller->actor($address->agent?->name);
        } catch (AuthorizationException) {
            throw new FileAddressGoneException;
        }

        $attachment = $addAttachment->handle($actor, $card, (string) $address->name, $request->getContent(true), $address);

        return response()->json(['attachment' => (new CardAnswers($caller))->attachment($attachment)], JsonResponse::HTTP_CREATED);
    }
}
