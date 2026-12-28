<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Actions\Cards\DeleteAttachment;
use App\Models\Agent;
use App\Models\Card;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('delete_attachment')]
#[Title('Delete an attachment')]
#[Description('Deletes a file from a card, for good.')]
#[IsDestructive]
#[IsOpenWorld(false)]
class DeleteAttachmentTool extends CardChangeTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            ...parent::schema($schema),
            'attachment' => $schema->integer()->description('The ID of the attachment, which get_card shows.')->required(),
        ];
    }

    public function handle(Request $request, DeleteAttachment $deleteAttachment): Response|ResponseFactory
    {
        return $this->changeCard(
            $request,
            fn (Agent|User $actor, Card $card) => $deleteAttachment->handle($actor, $this->lookup->part($card->attachments(), $request->get('attachment'), 'attachment')),
            fn (Card $card): array => ['attachments' => $this->answers->attachments($card)],
        );
    }
}
