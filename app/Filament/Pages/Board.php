<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Actions\Board\BoardTransaction;
use App\Actions\Cards\CreateCard;
use App\Actions\Cards\MoveCard;
use App\Actions\Cards\SetCardLabels;
use App\Enums\CardPlace;
use App\Exceptions\InvalidPlaceException;
use App\Exceptions\LimitReachedException;
use App\Filament\Resources\BoardLists\BoardListResource;
use App\Models\BoardList;
use App\Models\Card;
use App\Models\Label;
use App\Models\Project;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;

class Board extends Page
{
    private const int CARDS_AT_A_TIME = 50;

    private const string BOARD_CHANGED = 'The board has changed since you last saw it. You now see the latest version.';

    protected string $view = 'filament.pages.board';

    protected static ?string $title = 'Board';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedViewColumns;

    protected static ?int $navigationSort = 0;

    protected Width|string|null $maxContentWidth = Width::Full;

    #[Url(except: '')]
    public string $project = '';

    #[Url(except: '')]
    public string $label = '';

    #[Url(except: '')]
    public string $agent = '';

    #[Url(except: '')]
    public string $search = '';

    /**
     * How many cards each list shows, by list, where that is more than the first few.
     *
     * @var array<int, int>
     */
    #[Locked]
    public array $shown = [];

    public static function getRoutePath(Panel $panel): string
    {
        return '/';
    }

    /**
     * @return list<string>
     */
    public static function getNavigationItemActiveRoutePattern(): array
    {
        return [static::getRouteName(), ShowCard::getRouteName()];
    }

    public function getHeading(): string
    {
        return '';
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['project', 'label', 'agent', 'search'], true)) {
            $this->shown = [];
        }
    }

    public function clearFilters(): void
    {
        $this->reset('project', 'label', 'agent', 'search', 'shown');
    }

    public function showMore(int $listId): void
    {
        $this->shown[$listId] = $this->limit($listId) + self::CARDS_AT_A_TIME;
    }

    /**
     * @param  int|null  $anchorId  The card to place it before or after.
     */
    public function moveCard(MoveCard $moveCard, int $cardId, int $listId, CardPlace $place = CardPlace::Bottom, ?int $anchorId = null): bool
    {
        return $this->attempt('The card could not be moved', function () use ($moveCard, $cardId, $listId, $place, $anchorId): void {
            $card = $moveCard->handle(
                BoardListResource::actor(),
                $this->visibleCards()->findOrFail($cardId),
                BoardList::query()->findOrFail($listId),
                $place,
                $anchorId === null ? null : $this->visibleCards()->findOrFail($anchorId),
            );

            if ($anchorId !== null) {
                $this->shown[$listId] = max($this->limit($listId), $this->rank($card));
            }

            $this->explainHiddenCard($card, 'moved');
        });
    }

    public function addCard(CreateCard $createCard, int $listId, string $title, ?int $projectId = null): bool
    {
        $validator = Validator::make(['title' => $title], ['title' => ['required', 'max:255']]);

        if ($validator->fails()) {
            BoardListResource::notifyProblem('The card could not be added', $validator->errors()->first());

            return false;
        }

        return $this->attempt('The card could not be added', function () use ($createCard, $listId, $title, $projectId): void {
            $card = $createCard->handle(
                BoardListResource::actor(),
                BoardList::query()->findOrFail($listId),
                trim($title),
                project: $this->findProject($projectId),
            );

            $this->explainHiddenCard($card, 'added');
        });
    }

    public function newCardAction(): Action
    {
        $isLimited = BoardListResource::actor()->projectAccess()->isLimited();

        return Action::make('newCard')
            ->label('New card')
            ->icon(Heroicon::Plus)
            ->visible(fn (): bool => $this->canAddCards())
            ->modalWidth(Width::TwoExtraLarge)
            ->modalSubmitActionLabel('Create card')
            ->fillForm(fn (): array => [
                'list' => BoardList::query()->ordered()->value('id'),
                'project' => $this->projectForNewCards(),
            ])
            ->schema([
                TextInput::make('title')
                    ->required()
                    ->maxLength(255),
                Select::make('list')
                    ->options(fn (): Collection => BoardList::query()->ordered()->pluck('name', 'id'))
                    ->native()
                    ->selectablePlaceholder(false)
                    ->required(),
                Select::make('project')
                    ->options(fn (): Collection => $this->projects()->pluck('name', 'id'))
                    ->native()
                    ->placeholder('No project')
                    ->selectablePlaceholder(! $isLimited)
                    ->required($isLimited),
                Select::make('labels')
                    ->options(fn (): Collection => Label::query()->orderBy('name')->pluck('name', 'name'))
                    ->multiple()
                    ->placeholder('Choose labels'),
                Textarea::make('description')
                    ->helperText('You can use Markdown.')
                    ->rows(5)
                    ->maxLength(100_000),
            ])
            ->action(function (array $data, Action $action, BoardTransaction $board, CreateCard $createCard, SetCardLabels $setLabels): void {
                $isAdded = $this->attempt('The card could not be added', function () use ($data, $board, $createCard, $setLabels): void {
                    $actor = BoardListResource::actor();
                    $list = BoardList::query()->findOrFail((int) $data['list']);
                    $project = $this->findProject(filled($data['project']) ? (int) $data['project'] : null);

                    $card = $board->run(function () use ($actor, $list, $project, $data, $createCard, $setLabels): Card {
                        $card = $createCard->handle($actor, $list, $data['title'], $data['description'], $project);
                        $setLabels->handle($actor, $card, array_values($data['labels']));

                        return $card;
                    });

                    if (! $this->explainHiddenCard($card, 'added')) {
                        BoardListResource::notifyDone("{$card->key} added to {$list->name}");
                    }
                });

                if (! $isAdded) {
                    $action->halt();
                }
            });
    }

    public function editListAction(): Action
    {
        return $this->forList(BoardListResource::editAction()->name('editList'));
    }

    public function deleteListAction(): Action
    {
        return $this->forList(BoardListResource::deleteAction()->name('deleteList'));
    }

    private function forList(Action $action): Action
    {
        return $action
            ->record(fn (array $arguments): ?BoardList => BoardList::query()->find((int) ($arguments['list'] ?? 0)))
            ->visible(function (?BoardList $record): bool {
                if ($record === null) {
                    BoardListResource::notifyProblem('That list is gone', self::BOARD_CHANGED);
                    $this->dispatch('sync-action-modals', id: $this->getId(), newActionNestingIndex: null);
                }

                return $record !== null;
            });
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $lists = BoardList::query()->ordered()->get();
        $totals = $this->countByList($this->visibleCards());
        $matches = $this->isFiltered() ? $this->countByList($this->matchingCards()) : $totals;
        $working = $this->visibleCards()->claimed()->with('claimant')->get(['cards.id', 'list_id', 'claimed_by']);
        $projects = $this->projects();
        $labels = Label::query()->orderBy('name')->pluck('name', 'id');
        $agents = $working->pluck('claimant.name', 'claimed_by')->sort();

        return [
            'lists' => $lists,
            'totals' => $totals,
            'matches' => $matches,
            'cards' => $this->cardsByList($lists, $matches),
            'working' => $working,
            'projects' => $projects,
            'labels' => $labels,
            'agents' => $agents,
            'filters' => $this->describeFilters($projects->pluck('name', 'id'), $labels, $agents),
            'access' => BoardListResource::actor()->projectAccess(),
            'canAddCards' => $lists->isNotEmpty() && $this->canAddCards(),
            'cardsAtATime' => self::CARDS_AT_A_TIME,
            'canManageLists' => BoardListResource::canAccess(),
            'projectForNewCards' => $this->projectForNewCards(),
        ];
    }

    /**
     * @param  EloquentCollection<int, BoardList>  $lists
     * @param  Collection<int, int>  $matches
     * @return Collection<int, EloquentCollection<int, Card>>
     */
    private function cardsByList(EloquentCollection $lists, Collection $matches): Collection
    {
        /** @var EloquentCollection<int, Card> $cards */
        $cards = new EloquentCollection;

        foreach ($lists as $list) {
            if ($matches->has($list->id)) {
                $cards->push(...$this->matchingCards()
                    ->where('list_id', $list->id)
                    ->ordered()
                    ->limit($this->limit($list->id))
                    ->get(['cards.id', 'title', 'list_id', 'project_id', 'claimed_by', 'claim_active_at', 'webhooks_paused_at']));
            }
        }

        $cards->load([
            'project',
            'claimant',
            'labels' => fn ($labels) => $labels->orderBy('name'),
            'links' => fn ($links) => $links->select(['id', 'card_id', 'url', 'pull_request_state']),
            'blockers' => fn ($blockers) => $blockers->unfinished()->select(['cards.id', 'cards.project_id'])->orderBy('cards.id'),
        ])->loadCount([
            'attachments',
            'comments',
            'checklistItems',
            'checklistItems as done_items_count' => fn ($items) => $items->where('is_done', true),
        ]);

        return $lists->toBase()->mapWithKeys(fn (BoardList $list): array => [$list->id => $cards->where('list_id', $list->id)]);
    }

    /**
     * @param  Builder<Card>  $cards
     * @return Collection<int, int>
     */
    private function countByList(Builder $cards): Collection
    {
        return $cards->toBase()->groupBy('list_id')->selectRaw('list_id, count(*) as cards')->pluck('cards', 'list_id');
    }

    /**
     * @return Builder<Card>
     */
    private function visibleCards(): Builder
    {
        return Card::query()->onBoard()->visibleTo(BoardListResource::actor());
    }

    /**
     * @return Builder<Card>
     */
    private function matchingCards(): Builder
    {
        $search = trim($this->search);

        return $this->visibleCards()
            ->when($this->project !== '', fn (Builder $cards) => $cards->where('cards.project_id', (int) $this->project))
            ->when($this->label !== '', fn (Builder $cards) => $cards->whereRelation('labels', 'labels.id', (int) $this->label))
            ->when($this->agent !== '', fn (Builder $cards) => $cards->claimed()->where('cards.claimed_by', (int) $this->agent))
            ->when($search !== '', fn (Builder $cards) => $cards->whereTitleOrKey($search));
    }

    private function isFiltered(): bool
    {
        return $this->project !== '' || $this->label !== '' || $this->agent !== '' || trim($this->search) !== '';
    }

    /**
     * Never says what a filter stands for when the person can't choose it.
     *
     * @param  Collection<int, string>  $projects
     * @param  Collection<int, string>  $labels
     * @param  Collection<int, string>  $agents
     * @return array<string, string>
     */
    private function describeFilters(Collection $projects, Collection $labels, Collection $agents): array
    {
        return array_filter([
            'project' => $this->project === '' ? '' : 'Project: '.$projects->get((int) $this->project, 'not available'),
            'label' => $this->label === '' ? '' : 'Label: '.$labels->get((int) $this->label, 'not available'),
            'agent' => $this->agent === '' ? '' : 'Agent: '.$agents->get((int) $this->agent, 'not working now'),
            'search' => trim($this->search) === '' ? '' : 'Search: “'.trim($this->search).'”',
        ]);
    }

    private function limit(int $listId): int
    {
        return $this->shown[$listId] ?? self::CARDS_AT_A_TIME;
    }

    /**
     * @return EloquentCollection<int, Project>
     */
    private function projects(): EloquentCollection
    {
        return Project::query()->visibleTo(BoardListResource::actor())->whereNull('archived_at')->orderBy('name')->get();
    }

    private function findProject(?int $id): ?Project
    {
        return $id === null ? null : Project::query()->visibleTo(BoardListResource::actor())->findOrFail($id);
    }

    /**
     * Someone with project limits can only add cards to a project.
     */
    private function canAddCards(): bool
    {
        return ! BoardListResource::actor()->projectAccess()->isLimited() || $this->projects()->isNotEmpty();
    }

    private function projectForNewCards(): ?int
    {
        $projects = $this->projects();

        if ($projects->contains((int) $this->project)) {
            return (int) $this->project;
        }

        return BoardListResource::actor()->projectAccess()->isLimited() ? $projects->first()?->id : null;
    }

    private function explainHiddenCard(Card $card, string $change): bool
    {
        if ($this->matchingCards()->whereKey($card->id)->doesntExist()) {
            BoardListResource::notifyDone("{$card->key} {$change}, but the filters hide it");

            return true;
        }

        if ($this->rank($card) > $this->limit($card->list_id)) {
            BoardListResource::notifyDone("{$card->key} {$change} to {$card->list->name}, below the cards shown");

            return true;
        }

        return false;
    }

    /**
     * Where the card comes among the matching cards of its list, from 1.
     */
    private function rank(Card $card): int
    {
        return 1 + $this->matchingCards()
            ->where('list_id', $card->list_id)
            ->where(fn (Builder $above) => $above
                ->where('cards.position', '<', $card->position)
                ->orWhere(fn (Builder $same) => $same->where('cards.position', $card->position)->where('cards.id', '<', $card->id)))
            ->count();
    }

    /**
     * Someone else can change the board while a person looks at it.
     *
     * @param  Closure(): mixed  $change
     */
    private function attempt(string $problem, Closure $change): bool
    {
        try {
            $change();

            return true;
        } catch (LimitReachedException $exception) {
            BoardListResource::notifyProblem($problem, $exception->getMessage());

            return false;
        } catch (InvalidPlaceException|ModelNotFoundException|AuthorizationException) {
            BoardListResource::notifyProblem($problem, self::BOARD_CHANGED);

            return false;
        }
    }
}
