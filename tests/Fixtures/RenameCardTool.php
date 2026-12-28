<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use App\Actions\Cards\UpdateCard;
use App\Mcp\Tools\ChangeTool;
use App\Models\Card;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;

class RenameCardTool extends ChangeTool
{
    protected string $name = 'rename_card';

    public function handle(Request $request, UpdateCard $updateCard): Response
    {
        $actor = $this->actor($request);
        $card = Card::query()->visibleTo($actor)->sole();
        $updateCard->handle($actor, $card, $card->version, 'Renamed', null, $card->project);

        return Response::text("Renamed by {$actor->name}");
    }
}
