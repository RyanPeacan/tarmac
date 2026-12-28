<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\CardAnswers;
use App\Mcp\Concerns\IgnoresBlanks;
use App\Mcp\Lookup;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('get_card')]
#[Title('Get a card')]
#[Description('Shows everything on a card, with its newest comments. "hidden_blockers" and "hidden_blocks" count cards you can\'t see. Also finds archived and deleted cards, which "state" tells apart.')]
#[IsReadOnly]
#[IsOpenWorld(false)]
class GetCard extends Tool
{
    use IgnoresBlanks;

    public function schema(JsonSchema $schema): array
    {
        return [
            'card' => $schema->string()->description('The key of the card, such as '.config()->string('tarmac.card_prefix').'-42.')->required(),
            'comments_page' => $schema->integer()->min(1)->description('For older comments, the "next_page" of the comments in the last answer.'),
            'activity_page' => $schema->integer()->min(1)->description('Give 1 to also see who changed what on the card, and higher pages for older changes.'),
        ];
    }

    public function handle(Request $request, Lookup $lookup, CardAnswers $answers): ResponseFactory
    {
        $this->ignoreBlanks($request, 'comments_page', 'activity_page');
        $request->validate([
            'comments_page' => ['nullable', 'integer', 'between:1,1000000'],
            'activity_page' => ['nullable', 'integer', 'between:1,1000000'],
        ]);
        $activityPage = $request->get('activity_page');

        return Response::structured(['card' => $answers->details(
            $lookup->card($request->get('card')),
            (int) ($request->get('comments_page') ?? 1),
            $activityPage === null ? null : (int) $activityPage,
        )]);
    }
}
