<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Admin;

use App\Models\BoardList;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list_lists')]
#[Title('List the lists')]
#[Description('Lists the columns of the board in order, with their settings and the number of cards on the board.')]
#[IsReadOnly]
#[IsOpenWorld(false)]
class ListLists extends AdminTool
{
    public function handle(): ResponseFactory
    {
        Gate::forUser($this->caller->admin())->authorize('viewAny', BoardList::class);

        return Response::structured(['lists' => $this->answers->lists()]);
    }
}
