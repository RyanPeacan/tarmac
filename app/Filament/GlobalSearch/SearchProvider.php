<?php

declare(strict_types=1);

namespace App\Filament\GlobalSearch;

use App\Filament\Pages\ShowCard;
use App\Filament\Resources\ArchivedCards\ArchivedCardResource;
use App\Models\Card;
use Filament\GlobalSearch\GlobalSearchResult;
use Filament\GlobalSearch\GlobalSearchResults;
use Filament\GlobalSearch\Providers\DefaultGlobalSearchProvider;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Adds cards, which have no resource of their own, to what the resources find.
 */
class SearchProvider extends DefaultGlobalSearchProvider
{
    /** Of each kind. */
    public const int MOST_RESULTS = 10;

    public function getResults(string $query): GlobalSearchResults
    {
        $results = GlobalSearchResults::make()->category('Cards', $this->findCards($query));

        foreach (parent::getResults($query)?->getCategories() ?? [] as $name => $found) {
            $results->category($name, $found);
        }

        return $results;
    }

    /**
     * @return Collection<int, GlobalSearchResult>
     */
    private function findCards(string $search): Collection
    {
        $cards = fn (): Builder => Card::query()
            ->visibleTo(ArchivedCardResource::actor())
            ->with('project')
            ->latest('cards.id')
            ->limit(self::MOST_RESULTS)
            ->select(['cards.id', 'title', 'project_id', 'archived_at', 'deleted_at']);

        // The card with this key comes first, so titles that mention the key can't push it out.
        $found = $cards()->whereCardKey($search)->get()
            ->merge($cards()->whereTitleOrKey($search)->onBoard()->get());

        if ($found->count() < self::MOST_RESULTS) {
            $found = $found->merge($cards()->whereTitleOrKey($search)->get());
        }

        return $found
            ->take(self::MOST_RESULTS)
            ->sortByDesc(fn (Card $card): bool => $card->isOnBoard())
            ->toBase()
            ->map(fn (Card $card): GlobalSearchResult => new GlobalSearchResult(
                title: "{$card->key} · {$card->title}",
                url: ShowCard::getUrl(['cardKey' => $card->key]),
                details: $card->isOnBoard() ? [] : ['Status' => 'Archived'],
            ))
            ->values();
    }
}
