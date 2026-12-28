<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Admin;

use App\Actions\Users\CancelInvite;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('cancel_invite')]
#[Title('Cancel an invite')]
#[Description('Cancels the invite of a member who hasn\'t accepted it yet. Their link stops working and they are removed.')]
#[IsDestructive]
#[IsOpenWorld(false)]
class CancelInviteTool extends AdminTool
{
    public function schema(JsonSchema $schema): array
    {
        return ['member' => $schema->union(['string', 'integer'])->description('The email address or ID of the member, which list_users shows.')->required()];
    }

    public function handle(Request $request, CancelInvite $cancelInvite): Response|ResponseFactory
    {
        return $this->attempt(function () use ($request, $cancelInvite): array {
            $member = $this->lookup->member($request->get('member'));
            $cancelInvite->handle($this->caller->admin(), $member);

            return ['cancelled' => $member->only(['id', 'name', 'email'])];
        });
    }
}
