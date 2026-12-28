<?php

declare(strict_types=1);

namespace App\Access;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The one rule for which projects someone can see. Pages, actions and tools all use it.
 */
final readonly class ProjectAccess
{
    /**
     * @param  list<int>|null  $projectIds  Null means every project, and cards without one.
     */
    private function __construct(private ?array $projectIds) {}

    public static function everything(): self
    {
        return new self(null);
    }

    /**
     * @param  array<int>  $projectIds
     */
    public static function only(array $projectIds): self
    {
        return new self(array_values($projectIds));
    }

    public function isLimited(): bool
    {
        return $this->projectIds !== null;
    }

    public function allows(?int $projectId): bool
    {
        return $this->projectIds === null || in_array($projectId, $this->projectIds, true);
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     */
    public function restrict(Builder $query, string $projectColumn): void
    {
        if ($this->projectIds !== null) {
            $query->whereIn($projectColumn, $this->projectIds);
        }
    }
}
