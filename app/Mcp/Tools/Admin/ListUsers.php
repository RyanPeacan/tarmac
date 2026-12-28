<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Admin;

use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list_users')]
#[Title('List users')]
#[Description('Lists everyone who can sign in or is invited, by name, with their role and status.')]
#[IsReadOnly]
#[IsOpenWorld(false)]
class ListUsers extends AdminTool
{
    public function handle(): ResponseFactory
    {
        Gate::forUser($this->caller->admin())->authorize('viewAny', User::class);

        return Response::structured([
            'users' => User::query()->orderBy('name')->orderBy('id')->get()->map($this->answers->user(...))->all(),
        ]);
    }
}
