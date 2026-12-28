<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Admin;

use App\Actions\Users\ReactivateUser;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('reactivate_member')]
#[Title('Reactivate a member')]
#[Description('Lets a deactivated member sign in again, with their old password and authenticator app.')]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class ReactivateMemberTool extends AdminTool
{
    public function schema(JsonSchema $schema): array
    {
        return ['member' => $schema->union(['string', 'integer'])->description('The email address or ID of the member, which list_users shows.')->required()];
    }

    public function handle(Request $request, ReactivateUser $reactivateUser): Response|ResponseFactory
    {
        return $this->attempt(function () use ($request, $reactivateUser): array {
            $member = $this->lookup->member($request->get('member'));
            $reactivateUser->handle($this->caller->admin(), $member);

            return ['user' => $this->answers->user($member->refresh())];
        });
    }
}
