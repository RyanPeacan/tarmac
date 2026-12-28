<?php

declare(strict_types=1);

namespace App\Mcp\Concerns;

use App\Models\Agent;
use App\Models\BoardList;
use App\Models\Label;
use App\Models\Project;
use App\Models\Webhook;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

trait ChoosesByName
{
    /**
     * Where to find the choices that an answer leaves out, such as ", which get_board lists".
     */
    abstract protected function whereToSeeAll(): string;

    /**
     * @template TModel of Agent|BoardList|Project|Label|Webhook
     *
     * @param  Collection<int, TModel>  $choices
     * @param  string|null  $argument  The tool's argument, when it isn't called after the kind.
     * @return TModel
     *
     * @throws ValidationException
     */
    private function choose(string $kind, mixed $given, Collection $choices, ?string $argument = null): Agent|BoardList|Project|Label|Webhook
    {
        $argument ??= $kind;
        $one = $kind === 'agent' ? 'an agent' : "a {$kind}";

        if (! is_int($given) && (! is_string($given) || blank($given))) {
            $this->refuse($argument, "Give the name or ID of {$one} in \"{$argument}\". ".$this->describeChoices($choices));
        }

        $name = Str::lower(Str::squish((string) $given));
        $named = array_filter($choices->all(), fn (Agent|BoardList|Project|Label|Webhook $choice): bool => is_string($given) && Str::lower(Str::squish($choice->name)) === $name);

        if (count($named) > 1) {
            $this->refuse($argument, "More than one {$kind} has this name, so give an ID. ".$this->describeChoices(new Collection($named)));
        }

        return array_first($named)
            ?? array_find($choices->all(), fn (Agent|BoardList|Project|Label|Webhook $choice): bool => (string) $choice->id === $name)
            ?? $this->refuse($argument, "You can't see {$one} called \"".Str::limit((string) $given, 50).'". '.$this->describeChoices($choices));
    }

    /**
     * @param  Collection<int, covariant Agent|BoardList|Project|Label|Webhook>  $choices
     */
    private function describeChoices(Collection $choices): string
    {
        if ($choices->isEmpty()) {
            return 'There is none to choose from.';
        }

        $names = $choices->take(30)->map(fn (Agent|BoardList|Project|Label|Webhook $choice): string => "\"{$choice->name}\" (ID {$choice->id}"
            .($choice instanceof Project && $choice->repo !== null ? ", {$choice->repo})" : ')'));
        $others = $choices->count() - $names->count();

        return 'Choose from: '.$names->implode(', ').($others > 0 ? " and {$others} more{$this->whereToSeeAll()}" : '').'.';
    }

    /**
     * @throws ValidationException
     */
    private function refuse(string $argument, string $message): never
    {
        throw ValidationException::withMessages([$argument => $message]);
    }
}
