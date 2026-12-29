<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Enums\ActivityEvent;
use App\Enums\CardState;
use App\Filament\Pages\ShowCard;
use App\Models\Activity;
use App\Models\Agent;
use App\Models\Attachment;
use App\Models\Card;
use App\Models\CardLink;
use App\Models\ChecklistItem;
use App\Models\Comment;
use App\Models\Label;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection as BaseCollection;
use Illuminate\Support\Str;

/**
 * Describes cards to the caller of a tool, who may not see every card they are tied to.
 *
 * @phpstan-type Author array{type: string, name: string|null, via: string|null}
 */
final readonly class CardAnswers
{
    private const int ENTRIES_PER_PAGE = 20;

    public function __construct(private Caller $caller) {}

    /**
     * @return array<string, mixed>
     */
    public function summary(Card $card): array
    {
        return $this->summaries(new Collection([$card]))[0];
    }

    /**
     * @param  Collection<int, Card>  $cards
     * @return list<array<string, mixed>>
     */
    public function summaries(Collection $cards): array
    {
        $cards->load(['list', 'project', 'claimant', 'labels' => fn ($labels) => $labels->orderBy('name')]);
        $blocked = Card::query()->whereKey($cards->modelKeys())->whereHas('blockers', fn (Builder $blockers) => $blockers->unfinished())->pluck('id');
        $authors = $this->textAuthors($cards, 'title');

        return array_values($cards->map(fn (Card $card): array => [
            'key' => $card->key,
            'title' => $card->title,
            'title_by' => $authors->get($card->id),
            'version' => $card->version,
            'state' => $card->state()->value,
            'list' => $card->list->only(['id', 'name']),
            'project' => $card->project?->only(['id', 'name']),
            'labels' => $card->labels->map(fn (Label $label): string => $label->name)->all(),
            'blocked' => $card->state() === CardState::OnBoard && $blocked->contains($card->id),
            'claimed_by' => $card->isClaimed() ? $card->claimant?->name : null,
            'claim_ends_at' => $card->claimEndsAt()?->toIso8601ZuluString(),
        ])->all());
    }

    /**
     * @param  int|null  $activityPage  Null leaves the activity out.
     * @return array<string, mixed>
     */
    public function details(Card $card, int $commentsPage, ?int $activityPage): array
    {
        $isUnfinished = $card->isUnfinished();

        return [
            ...$this->summary($card),
            'project' => $card->project === null ? null : [...$card->project->only(['id', 'name', 'repo']), 'links' => $card->project->describeLinks()],
            'url' => ShowCard::getUrl(['cardKey' => $card->key]),
            'created_at' => $card->created_at?->toIso8601ZuluString(),
            'description' => $card->description,
            'description_by' => $card->description === null ? null : $this->textAuthors(new Collection([$card]), 'description')->get($card->id),
            'checklist' => $this->checklist($card),
            'links' => $this->links($card),
            'attachments' => $this->attachments($card),
            ...$this->blockers($card),
            'blocks' => $isUnfinished ? $this->related($card->blocks()->onBoard()->visibleTo($this->caller->client)->getQuery()) : [],
            'hidden_blocks' => $isUnfinished ? $this->countHidden($card->blocks()->onBoard()->getQuery()) : 0,
            'watchers' => $this->watchers($card),
            'comments' => $this->comments($card, $commentsPage),
            ...($activityPage === null ? [] : ['activity' => $this->activity($card, $activityPage)]),
        ];
    }

    /**
     * @return list<string>
     */
    public function watchers(Card $card): array
    {
        return array_values($card->watchers()->get()->map(fn (Agent $agent): string => $agent->name)->all());
    }

    /**
     * @return array{blocked_by: list<array<string, mixed>>, hidden_blockers: int}
     */
    public function blockers(Card $card): array
    {
        return [
            'blocked_by' => $this->related($card->blockers()->withTrashed()->visibleTo($this->caller->client)->getQuery()),
            'hidden_blockers' => $this->countHidden($card->blockers()->unfinished()->getQuery()),
        ];
    }

    /**
     * @param  Builder<Card>  $cards
     * @return list<array<string, mixed>>
     */
    private function related(Builder $cards): array
    {
        $cards = $cards->orderBy('cards.id')->get('cards.*');
        $summaries = $this->summaries($cards);

        return array_values($cards->map(fn (Card $card, int $index): array => [
            ...array_intersect_key($summaries[$index], array_flip(['key', 'title', 'title_by', 'state', 'list'])),
            'finished' => ! $card->isUnfinished(),
        ])->all());
    }

    /**
     * @param  Builder<Card>  $cards
     */
    private function countHidden(Builder $cards): int
    {
        return $cards->count() - (clone $cards)->visibleTo($this->caller->client)->count();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function checklist(Card $card): array
    {
        $items = $card->checklistItems()->orderBy('id')->get();
        $authors = $this->partAuthors($card, $items->toBase()->pluck('id'), 'item_id', 'text', [ActivityEvent::ChecklistItemAdded, ActivityEvent::ChecklistItemEdited]);

        return array_values($items->map(fn (ChecklistItem $item): array => [
            ...$item->only(['id', 'text', 'is_done']),
            'text_by' => $authors->get($item->id),
        ])->all());
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function links(Card $card): array
    {
        $links = $card->links()->orderBy('id')->get();
        $ids = $links->toBase()->pluck('id');
        $events = [ActivityEvent::LinkAdded, ActivityEvent::LinkEdited];
        $urlAuthors = $this->partAuthors($card, $ids, 'link_id', 'url', $events);
        $titleAuthors = $this->partAuthors($card, $ids, 'link_id', 'title', $events);

        return array_values($links->map(fn (CardLink $link): array => [
            ...$link->only(['id', 'url', 'title']),
            'pull_request' => $link->pullRequestState() === null ? null : ['state' => $link->pullRequestState()->value],
            'url_by' => $urlAuthors->get($link->id),
            'title_by' => $link->title === null ? null : $titleAuthors->get($link->id),
        ])->all());
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function attachments(Card $card): array
    {
        return array_values($card->attachments()->with('uploader')->orderBy('id')->get()->map($this->attachment(...))->all());
    }

    /**
     * @return array<string, mixed>
     */
    public function attachment(Attachment $attachment): array
    {
        return [
            'id' => $attachment->id,
            'name' => $attachment->name,
            'type' => $attachment->type->value,
            'bytes' => $attachment->size,
            'by' => $this->author($attachment->uploader_type, $attachment->uploader->name, $attachment->via),
            'at' => $attachment->created_at?->toIso8601ZuluString(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function comments(Card $card, int $page): array
    {
        return $this->page($card->comments()->with('author')->getQuery(), $page, fn (Collection $comments): array => array_values($comments->map($this->comment(...))->all()));
    }

    /**
     * @return array<string, mixed>
     */
    public function comment(Comment $comment): array
    {
        return [
            'id' => $comment->id,
            'by' => $this->author($comment->author_type, $comment->author->name, $comment->via),
            'at' => $comment->created_at?->toIso8601ZuluString(),
            'edited' => $comment->updated_at?->notEqualTo($comment->created_at) ?? false,
            'text' => $comment->body,
        ];
    }

    /**
     * Comments are listed apart, so adding one isn't repeated here.
     *
     * @return array<string, mixed>
     */
    private function activity(Card $card, int $page): array
    {
        $activities = $card->activities()->getQuery()->where('event', '!=', ActivityEvent::CommentAdded);

        return $this->page($activities, $page, function (Collection $activities): array {
            $id = fn (Activity $activity): int => (int) Str::afterLast((string) $activity->blockerKey(), '-');
            $visible = Card::withTrashed()->visibleTo($this->caller->client)->whereKey($activities->map($id)->unique()->all())->pluck('id');

            return array_values($activities->map(fn (Activity $activity): array => [
                'at' => $activity->created_at->toIso8601ZuluString(),
                'by' => $this->author($activity->actor_type, $activity->actor_name, $activity->via),
                'event' => $activity->event->getLabel(),
                'detail' => $activity->blockerKey() === null || $visible->contains($id($activity)) ? $activity->detail() : 'A card you can\'t see',
            ])->all());
        });
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $entries
     * @param  Closure(Collection<int, TModel>): list<array<string, mixed>>  $describe
     * @return array{newest_first: list<array<string, mixed>>, total: int, next_page: int|null}
     */
    private function page(Builder $entries, int $page, Closure $describe): array
    {
        $total = $entries->count();

        return [
            'newest_first' => $describe($entries->latest('id')->forPage($page, self::ENTRIES_PER_PAGE)->get()),
            'total' => $total,
            'next_page' => $total > $page * self::ENTRIES_PER_PAGE ? $page + 1 : null,
        ];
    }

    /**
     * Who last wrote the title or description of each card.
     *
     * @param  Collection<int, Card>  $cards
     * @return BaseCollection<int, Author>
     */
    private function textAuthors(Collection $cards, string $field): BaseCollection
    {
        if ($cards->isEmpty()) {
            return new BaseCollection;
        }

        $latest = Activity::query()
            ->selectRaw('max(id) as latest')
            ->where('subject_type', (new Card)->getMorphClass())
            ->whereIn('subject_id', $cards->modelKeys())
            ->where(fn (Builder $writing) => $writing
                ->where('event', ActivityEvent::CardCreated)
                ->orWhere(fn (Builder $edit) => $edit->where('event', ActivityEvent::CardEdited)->where('properties->changed', 'like', "%{$field}%")))
            ->groupBy('subject_id');

        return Activity::query()
            ->whereIn('id', $latest->pluck('latest'))
            ->get()
            ->toBase()
            ->mapWithKeys(fn (Activity $activity): array => [(int) $activity->subject_id => $this->author($activity->actor_type, $activity->actor_name, $activity->via)]);
    }

    /**
     * Who last wrote this field of each checklist item or link. Edits from before "changed"
     * was recorded count as well.
     *
     * @param  BaseCollection<int, int>  $ids
     * @param  list<ActivityEvent>  $events
     * @return BaseCollection<int, Author>
     */
    private function partAuthors(Card $card, BaseCollection $ids, string $property, string $field, array $events): BaseCollection
    {
        if ($ids->isEmpty()) {
            return new BaseCollection;
        }

        $latest = $card->activities()
            ->selectRaw('max(id) as latest')
            ->whereIn('event', $events)
            ->whereIn("properties->{$property}", $ids)
            ->where(fn (Builder $writing) => $writing->whereNull('properties->changed')->orWhere('properties->changed', 'like', "%{$field}%"))
            ->groupBy("properties->{$property}");

        return Activity::query()
            ->whereIn('id', $latest->pluck('latest'))
            ->get()
            ->toBase()
            ->mapWithKeys(fn (Activity $activity): array => [
                (int) ($activity->properties[$property] ?? 0) => $this->author($activity->actor_type, $activity->actor_name, $activity->via),
            ]);
    }

    /**
     * @return Author
     */
    private function author(?string $type, ?string $name, ?string $via): array
    {
        return [
            'type' => match ($type) {
                'agent' => 'agent',
                null => 'server',
                default => 'person',
            },
            'name' => $name,
            'via' => $via,
        ];
    }
}
