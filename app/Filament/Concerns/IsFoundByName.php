<?php

declare(strict_types=1);

namespace App\Filament\Concerns;

use App\Filament\GlobalSearch\SearchProvider;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Lets the search in the top bar find the records of a resource by name. A result opens the resource's page, searched for that name.
 */
trait IsFoundByName
{
    public static function getRecordTitleAttribute(): string
    {
        return 'name';
    }

    public static function getGlobalSearchResultsLimit(): int
    {
        return SearchProvider::MOST_RESULTS;
    }

    /**
     * @param  Builder<covariant Model>  $query
     */
    public static function modifyGlobalSearchQuery(Builder $query, string $search): void
    {
        $query->orderBy('name');
    }

    public static function getGlobalSearchResultUrl(Model $record): string
    {
        return self::getUrl(parameters: ['search' => $record->getAttribute('name')]);
    }
}
