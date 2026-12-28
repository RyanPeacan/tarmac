<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Admin;

use App\Actions\Users\DeactivateUser;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('deactivate_member')]
#[Title('Deactivate a member')]
#[Description('Signs a member out everywhere, disconnects their chat apps and stops them from signing in. Their cards and comments stay.')]
#[IsDestructive]
#[IsOpenWorld(false)]
class DeactivateMemberTool extends AdminTool
{
    public function schema(JsonSchema $schema): array
    {
        return ['member' => $schema->union(['string', 'integer'])->description('The email address or ID of the member, which list_users shows.')->required()];
    }

    public function handle(Request $request, DeactivateUser $deactivateUser): Response|ResponseFactory
    {
        return $this->attempt(function () use ($request, $deactivateUser): array {
            $member = $this->lookup->member($request->get('member'));
            $deactivateUser->handle($this->caller->admin(), $member);

            return ['user' => $this->answers->user($member->refresh())];
        });
    }
}
