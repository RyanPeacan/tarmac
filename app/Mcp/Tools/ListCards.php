<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Caller;
use App\Mcp\CardAnswers;
use App\Mcp\Concerns\IgnoresBlanks;
use App\Mcp\Lookup;
use App\Models\Agent;
use App\Models\BoardList;
use App\Models\Card;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list_cards')]
#[Title('List cards')]
#[Description('Lists the cards you can see, in the order of the board. Every filter is optional, and a card has to match all of them. Read a whole card with get_card.')]
#[IsReadOnly]
#[IsOpenWorld(false)]
class ListCards extends Tool
{
    use IgnoresBlanks;

    private const int CARDS_PER_PAGE = 25;

    public function schema(JsonSchema $schema): array
    {
        return [
            'list' => $schema->union(['string', 'integer'])->description('The name or ID of a list.'),
            'project' => $schema->union(['string', 'integer'])->description('The name or ID of a project.'),
            'label' => $schema->union(['string', 'integer'])->description('The name or ID of a label.'),
            'claimed_by' => $schema->string()->description('The name of the agent that holds the card.'),
            'search' => $schema->string()->description('Words from the title, or the key of a card.'),
            'archived' => $schema->boolean()->description('Whether to list archived cards instead of the ones on the board.'),
            'per_page' => $schema->integer()->min(1)->max(100)->description('How many cards to show at a time. The default is '.self::CARDS_PER_PAGE.'.'),
            'page' => $schema->integer()->min(1)->description('The page to show, from "next_page" in the last answer.'),
        ];
    }

    public function handle(Request $request, Caller $caller, Lookup $lookup, CardAnswers $answers): ResponseFactory
    {
        $this->ignoreBlanks($request, 'claimed_by', 'per_page', 'page');
        $request->validate([
            'claimed_by' => ['nullable', 'string', 'max:255'],
            'search' => ['nullable', 'string', 'max:255'],
            'archived' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
            'page' => ['nullable', 'integer', 'between:1,1000000'],
        ]);

        $page = (int) ($request->get('page') ?? 1);
        $perPage = (int) ($request->get('per_page') ?? self::CARDS_PER_PAGE);
        $search = trim((string) $request->get('search'));

        $cards = Card::query()
            ->visibleTo($caller->client)
            ->when(
                $request->boolean('archived'),
                fn (Builder $cards) => $cards->whereNotNull('cards.archived_at'),
                fn (Builder $cards) => $cards->onBoard(),
            )
            ->when($search !== '', fn (Builder $cards) => $cards->whereTitleOrKey($search));

        if ($request->get('list') !== null) {
            $cards->where('cards.list_id', $lookup->list($request->get('list'))->id);
        }

        if ($request->get('project') !== null) {
            $cards->where('cards.project_id', $lookup->project($request->get('project'))->id);
        }

        if ($request->get('label') !== null) {
            $cards->whereRelation('labels', 'labels.id', $lookup->label($request->get('label'))->id);
        }

        if ($request->get('claimed_by') !== null) {
            $agents = Agent::query()->get()->filter(fn (Agent $agent): bool => $agent->isNamed($request->get('claimed_by')));
            $cards->claimed()->whereIn('cards.claimed_by', $agents->modelKeys());
        }

        $total = $cards->count();

        return Response::structured([
            'cards' => $answers->summaries($cards
                ->orderBy(BoardList::query()->select('position')->whereColumn('lists.id', 'cards.list_id'))
                ->orderBy('cards.list_id')
                ->ordered()
                ->forPage($page, $perPage)
                ->get()),
            'total' => $total,
            'next_page' => $total > $page * $perPage ? $page + 1 : null,
        ]);
    }
}
