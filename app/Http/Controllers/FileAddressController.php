<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\Cards\AddAttachment;
use App\Actions\Projects\SetProjectIcon;
use App\Attachments\FileResponse;
use App\Exceptions\FileAddressGoneException;
use App\Exceptions\InvalidFileException;
use App\Mcp\CardAnswers;
use App\Mcp\ProjectAnswers;
use App\Models\Attachment;
use App\Models\Card;
use App\Models\FileAddress;
use App\Models\Project;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The one-time addresses that start_upload, start_project_icon_upload and get_attachment give out.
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
        $file = $response->make($request, $attachment->path, $attachment->name, $attachment->type, $attachment->size);

        return $address->markUsed() ? $file : throw new FileAddressGoneException;
    }

    public function store(Request $request, AddAttachment $addAttachment, SetProjectIcon $setIcon, string $secret): JsonResponse
    {
        $address = FileAddress::usable($secret)->whereNull('attachment_id')->first();
        $caller = $address?->caller() ?? throw new FileAddressGoneException;
        // The address decides what the file is for, never the request.
        $target = $address->project_id === null
            ? Card::withTrashed()->visibleTo($caller->client)->find($address->card_id)
            : Project::query()->visibleTo($caller->client)->whereNull('archived_at')->find($address->project_id);
        $target ?? throw new FileAddressGoneException;
        $actor = $address->actor() ?? throw new FileAddressGoneException;

        // PHP has already taken such a body apart, so nothing would be left to read.
        if (str_starts_with((string) $request->header('Content-Type'), 'multipart/')) {
            throw InvalidFileException::form();
        }

        if ($target instanceof Project) {
            $project = $setIcon->handle($actor, $target, $request->getContent(true), $address);

            return response()->json(['project' => (new ProjectAnswers)->describe($project)], JsonResponse::HTTP_CREATED);
        }

        $attachment = $addAttachment->handle($actor, $target, (string) $address->name, $request->getContent(true), $address);

        return response()->json(['attachment' => (new CardAnswers($caller))->attachment($attachment)], JsonResponse::HTTP_CREATED);
    }
}
