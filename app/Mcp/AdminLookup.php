<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Mcp\Concerns\ChoosesByName;
use App\Models\Agent;
use App\Models\BoardList;
use App\Models\Project;
use App\Models\User;
use App\Models\Webhook;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Finds what is named in the arguments of a tool on /mcp/admin.
 */
final readonly class AdminLookup
{
    use ChoosesByName;

    /**
     * @throws ValidationException
     */
    public function list(mixed $nameOrId, string $argument = 'list'): BoardList
    {
        return $this->choose('list', $nameOrId, BoardList::query()->ordered()->get(), $argument);
    }

    /**
     * @throws ValidationException
     */
    public function webhook(mixed $nameOrId): Webhook
    {
        return $this->choose('webhook', $nameOrId, Webhook::query()->orderBy('name')->get());
    }

    /**
     * @param  array<mixed>  $namesOrIds
     * @return list<int>
     *
     * @throws ValidationException
     */
    public function listIds(array $namesOrIds): array
    {
        return $this->ids('list', $namesOrIds, BoardList::query()->ordered()->get());
    }

    /**
     * @param  array<mixed>  $namesOrIds
     * @return list<int>
     *
     * @throws ValidationException
     */
    public function agentIds(array $namesOrIds): array
    {
        return $this->ids('agent', $namesOrIds, Agent::query()->orderBy('name')->get());
    }

    /**
     * @param  array<mixed>  $namesOrIds
     * @return list<int>
     *
     * @throws ValidationException
     */
    public function projectIds(array $namesOrIds): array
    {
        return $this->ids('project', $namesOrIds, Project::query()->orderBy('name')->orderBy('id')->get());
    }

    /**
     * @throws ValidationException
     */
    public function member(mixed $emailOrId): User
    {
        if (! is_int($emailOrId) && (! is_string($emailOrId) || blank($emailOrId))) {
            $this->refuse('member', 'Give an email address or ID in "member". list_users shows them.');
        }

        $given = Str::lower(trim((string) $emailOrId));

        return User::query()->where(ctype_digit($given) ? 'id' : 'email', $given)->first()
            ?? $this->refuse('member', 'There is nobody with the email address or ID "'.Str::limit($given, 50).'". list_users shows everyone.');
    }

    /**
     * @template TModel of Agent|BoardList|Project
     *
     * @param  array<mixed>  $namesOrIds
     * @param  Collection<int, TModel>  $choices
     * @return list<int>
     */
    private function ids(string $kind, array $namesOrIds, Collection $choices): array
    {
        return array_values(array_map(fn (mixed $given): int => $this->choose($kind, $given, $choices, "{$kind}s")->id, $namesOrIds));
    }

    protected function whereToSeeAll(): string
    {
        return '';
    }
}
