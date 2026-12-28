<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Mcp\Concerns\ChoosesByName;
use App\Models\BoardList;
use App\Models\Card;
use App\Models\Label;
use App\Models\Project;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Finds what a caller names in a tool's arguments. Something the caller can't see gets the
 * same answer as something that doesn't exist.
 */
final readonly class Lookup
{
    use ChoosesByName;

    public function __construct(private Caller $caller) {}

    /**
     * Also finds archived and deleted cards.
     *
     * @throws ValidationException
     */
    public function card(mixed $key, string $argument = 'card'): Card
    {
        $example = config()->string('tarmac.card_prefix').'-42';

        if (! is_string($key) || blank($key)) {
            $this->refuse($argument, "Give the key of a card in \"{$argument}\", such as {$example}.");
        }

        return Card::withTrashed()->visibleTo($this->caller->client)->whereCardKey($key)->first()
            ?? $this->refuse($argument, 'You can\'t see a card called "'.Str::limit($key, 50)."\". Keys look like {$example}.");
    }

    /**
     * A comment, link, attachment or checklist item. One on another card gets the same answer as one that doesn't exist.
     *
     * @template TModel of Model
     *
     * @param  HasMany<TModel, Card>  $parts
     * @return TModel
     *
     * @throws ValidationException
     */
    public function part(HasMany $parts, mixed $id, string $argument): Model
    {
        $id = filter_var($id, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE)
            ?? $this->refuse($argument, "Give the ID of the {$argument}, which get_card shows.");

        return $parts->getQuery()->whereKey($id)->first()
            ?? $this->refuse($argument, "{$parts->getParent()->key} has no {$argument} with the ID {$id}. get_card shows the IDs.");
    }

    /**
     * @throws ValidationException
     */
    public function list(mixed $nameOrId): BoardList
    {
        return $this->choose('list', $nameOrId, BoardList::query()->ordered()->get());
    }

    /**
     * @throws ValidationException
     */
    public function project(mixed $nameOrId): Project
    {
        return $this->choose('project', $nameOrId, $this->projects()->get());
    }

    /**
     * The project to put a card in. An empty name means none, which someone with project limits can't choose.
     *
     * @throws ValidationException
     */
    public function projectForCard(mixed $nameOrId): ?Project
    {
        if ($nameOrId !== null && $nameOrId !== '') {
            return $this->project($nameOrId);
        }

        return $this->caller->projectAccess()->isLimited()
            ? $this->refuse('project', 'Say which project the card belongs to, in "project". '.$this->describeChoices($this->projects()->get()))
            : null;
    }

    /**
     * @throws ValidationException
     */
    public function label(mixed $nameOrId): Label
    {
        return $this->choose('label', $nameOrId, Label::query()->orderBy('name')->get());
    }

    /**
     * Turns IDs into names. A name that no label has yet stays as it is, because it may be a new one.
     *
     * @param  array<mixed>  $namesOrIds
     * @return list<string>
     *
     * @throws ValidationException
     */
    public function labelNames(array $namesOrIds): array
    {
        $isIdInQuotes = fn (string $label): bool => ctype_digit($label)
            && Label::named($label) === null
            && Label::query()->whereKey((int) $label)->exists();

        return array_values(array_map(fn (mixed $label): string => match (true) {
            is_int($label) => $this->label($label)->name,
            is_string($label) && Str::length($label) <= 255 => $isIdInQuotes($label) ? $this->label($label)->name : $label,
            default => $this->refuse('labels', 'Give each label as a name of at most 255 characters, or as an ID.'),
        }, $namesOrIds));
    }

    /**
     * @return Builder<Project>
     */
    public function projects(bool $archived = false): Builder
    {
        return Project::query()->visibleTo($this->caller->client)->whereNull('archived_at', not: $archived)->orderBy('name')->orderBy('id');
    }

    protected function whereToSeeAll(): string
    {
        return ', which get_board lists';
    }
}
