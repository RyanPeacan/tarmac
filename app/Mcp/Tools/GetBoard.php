<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Caller;
use App\Mcp\Lookup;
use App\Models\BoardList;
use App\Models\Card;
use App\Models\Label;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('get_board')]
#[Title('Get the board')]
#[Description('Shows every list in order, with the number of cards in it that you can see, and the labels and projects you can use. A card in a list with "finished" no longer blocks others.')]
#[IsReadOnly]
#[IsOpenWorld(false)]
class GetBoard extends Tool
{
    public function handle(Caller $caller, Lookup $lookup): ResponseFactory
    {
        $counts = Card::query()
            ->onBoard()
            ->visibleTo($caller->client)
            ->toBase()
            ->groupBy('list_id')
            ->selectRaw('list_id, count(*) as cards')
            ->pluck('cards', 'list_id');

        return Response::structured([
            'lists' => BoardList::query()->ordered()->get()->map(fn (BoardList $list): array => [
                'id' => $list->id,
                'name' => $list->name,
                'finished' => $list->is_finished,
                'cards' => (int) $counts->get($list->id, 0),
            ])->all(),
            'labels' => Label::query()->orderBy('name')->get(['id', 'name'])->toArray(),
            'projects' => $lookup->projects()->get(['id', 'name', 'repo'])->toArray(),
        ]);
    }
}
