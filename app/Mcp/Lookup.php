<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Models\BoardList;
use App\Models\Card;
use App\Models\Label;
use App\Models\Project;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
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
    private const int CHOICES_SHOWN = 30;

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

    /**
     * @template TModel of BoardList|Project|Label
     *
     * @param  Collection<int, TModel>  $choices
     * @return TModel
     */
    private function choose(string $kind, mixed $given, Collection $choices): BoardList|Project|Label
    {
        if (! is_int($given) && (! is_string($given) || blank($given))) {
            $this->refuse($kind, "Give the name or ID of a {$kind} in \"{$kind}\". ".$this->describeChoices($choices));
        }

        $name = Str::lower(Str::squish((string) $given));
        $named = array_filter($choices->all(), fn (BoardList|Project|Label $choice): bool => is_string($given) && Str::lower(Str::squish($choice->name)) === $name);

        if (count($named) > 1) {
            $this->refuse($kind, "More than one {$kind} has this name, so give an ID. ".$this->describeChoices(new Collection($named)));
        }

        return array_first($named)
            ?? array_find($choices->all(), fn (BoardList|Project|Label $choice): bool => (string) $choice->id === $name)
            ?? $this->refuse($kind, "You can't see a {$kind} called \"".Str::limit((string) $given, 50).'". '.$this->describeChoices($choices));
    }

    /**
     * @param  Collection<int, covariant BoardList|Project|Label>  $choices
     */
    private function describeChoices(Collection $choices): string
    {
        if ($choices->isEmpty()) {
            return 'There is none to choose from.';
        }

        $names = $choices->take(self::CHOICES_SHOWN)->map(fn (BoardList|Project|Label $choice): string => "\"{$choice->name}\" (ID {$choice->id}"
            .($choice instanceof Project && $choice->repo !== null ? ", {$choice->repo})" : ')'));
        $others = $choices->count() - $names->count();

        return 'Choose from: '.$names->implode(', ').($others > 0 ? " and {$others} more, which get_board lists" : '').'.';
    }

    /**
     * @throws ValidationException
     */
    private function refuse(string $argument, string $message): never
    {
        throw ValidationException::withMessages([$argument => $message]);
    }
}
