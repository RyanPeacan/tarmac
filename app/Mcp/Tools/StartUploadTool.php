<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Actions\Cards\CreateFileAddress;
use App\Models\Agent;
use App\Models\Attachment;
use App\Models\Card;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('start_upload')]
#[Title('Start an upload')]
#[Description('Gives you an address to send one file to, which puts it on the card. Send the file itself with PUT, such as: curl -T screenshot.png "<url>". No token is needed, so keep the address to yourself. It works once, for 10 minutes. If a file is refused, the answer says why, and you can send another one to the same address. Takes images (PNG, JPEG, GIF, WebP), PDF, ZIP, MP4 and UTF-8 text, such as Markdown.')]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class StartUploadTool extends CardChangeTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            ...parent::schema($schema),
            'name' => $schema->string()->description('The name to show for the file, such as screenshot.png.')->required(),
        ];
    }

    public function handle(Request $request, CreateFileAddress $createAddress): Response|ResponseFactory
    {
        return $this->changeCard(
            $request,
            function (Agent|User $actor, Card $card) use ($request, $createAddress): array {
                $request->validate(['name' => ['required', 'string', 'max:'.Attachment::LONGEST_NAME]]);
                Gate::forUser($actor)->authorize('update', $card);

                return $createAddress->toUpload($this->caller->client, $actor instanceof Agent ? $actor : null, $card, $request->get('name'));
            },
            fn (Card $card, array $address): array => ['upload' => [
                'method' => 'PUT',
                ...$address,
                'max_bytes' => config()->integer('tarmac.attachment_max_mb') * 1024 * 1024,
            ]],
        );
    }
}
