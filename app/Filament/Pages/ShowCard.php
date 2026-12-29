<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Actions\Board\BoardTransaction;
use App\Actions\Cards\AddBlocker;
use App\Actions\Cards\AddChecklistItem;
use App\Actions\Cards\AddComment;
use App\Actions\Cards\AddLink;
use App\Actions\Cards\ArchiveCard;
use App\Actions\Cards\DeleteAttachment;
use App\Actions\Cards\DeleteCard;
use App\Actions\Cards\DeleteComment;
use App\Actions\Cards\MoveCard;
use App\Actions\Cards\PurgeTrash;
use App\Actions\Cards\ReleaseCard;
use App\Actions\Cards\RemoveBlocker;
use App\Actions\Cards\RemoveChecklistItem;
use App\Actions\Cards\RemoveLink;
use App\Actions\Cards\RestoreCard;
use App\Actions\Cards\ResumeCardWebhooks;
use App\Actions\Cards\SetCardLabels;
use App\Actions\Cards\SetPullRequestState;
use App\Actions\Cards\UnwatchCard;
use App\Actions\Cards\UpdateCard;
use App\Actions\Cards\UpdateChecklistItem;
use App\Actions\Cards\UpdateComment;
use App\Actions\Cards\UpdateLink;
use App\Actions\Cards\WatchCard;
use App\Enums\ActivityEvent;
use App\Enums\PullRequestState;
use App\Exceptions\CircularBlockerException;
use App\Exceptions\InvalidLinkException;
use App\Exceptions\LimitReachedException;
use App\Filament\Resources\ArchivedCards\ArchivedCardResource;
use App\Models\Activity;
use App\Models\Agent;
use App\Models\BoardList;
use App\Models\Card;
use App\Models\CardLink;
use App\Models\Comment;
use App\Models\Label;
use App\Models\Project;
use App\Support\MarkdownPage;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\Width;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Js;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

class ShowCard extends Page
{
    private const int ENTRIES_AT_A_TIME = 50;

    private const int LONGEST_TEXT = 100_000;

    private const string CARD_CHANGED = 'The card has changed since you last saw it. You now see the latest version.';

    protected string $view = 'filament.pages.card';

    protected static ?string $slug = 'cards';

    protected static bool $shouldRegisterNavigation = false;

    #[Locked]
    public int $cardId;

    public string $listId = '';

    public string $projectId = '';

    /**
     * The title and description being typed.
     *
     * @var array{title: string, description: string}
     */
    public array $text = ['title' => '', 'description' => ''];

    /**
     * The title and description the typing started from, or null when nobody is editing.
     *
     * @var array{title: string, description: string}|null
     */
    #[Locked]
    public ?array $textBefore = null;

    /**
     * What someone else wrote meanwhile, as last shown to the person editing.
     *
     * @var array<string, string>
     */
    #[Locked]
    public array $theirText = [];

    public string $newItem = '';

    #[Locked]
    public ?int $editedItemId = null;

    public string $itemText = '';

    #[Locked]
    public string $itemTextBefore = '';

    #[Locked]
    public bool $isItemChanged = false;

    public string $newComment = '';

    #[Locked]
    public ?int $editedCommentId = null;

    public string $commentText = '';

    #[Locked]
    public string $commentTextBefore = '';

    #[Locked]
    public string $timeline = 'all';

    #[Locked]
    public int $shown = self::ENTRIES_AT_A_TIME;

    public static function getRoutePath(Panel $panel): string
    {
        return '/cards/{cardKey}';
    }

    public function mount(string $cardKey): void
    {
        $this->cardId = $this->visibleCards()->whereCardKey($cardKey)->firstOrFail()->id;
    }

    public function getTitle(): string
    {
        $card = $this->card();

        return "{$card->key}: {$card->title}";
    }

    public function getHeading(): string
    {
        return '';
    }

    public function startEditing(string $field = 'title'): void
    {
        $this->textBefore = $this->text = $this->currentText($this->card());
        $this->focus($field === 'description' ? 'card-description' : 'card-title');
    }

    public function stopEditing(): void
    {
        $this->reset('text', 'textBefore', 'theirText');
        $this->resetValidation();
        $this->focus('card-edit');
    }

    /**
     * Keeps both changes when someone else changed the other field, and saves
     * nothing when they changed the same one. The page then shows their text.
     */
    public function saveText(BoardTransaction $board, UpdateCard $updateCard): void
    {
        if ($this->textBefore === null) {
            return;
        }

        $this->text['title'] = trim($this->text['title']);
        $this->validate([
            'text.title' => ['required', 'string', 'max:255'],
            'text.description' => ['nullable', 'string', 'max:'.self::LONGEST_TEXT],
        ], attributes: ['text.title' => 'title', 'text.description' => 'description']);

        $isSaved = null;
        $this->attempt('Your text was not saved', function () use ($board, $updateCard, &$isSaved): void {
            $isSaved = $board->run(function () use ($updateCard): bool {
                $card = $this->card();

                if ($this->conflicts($card) !== []) {
                    return false;
                }

                $text = array_merge($this->currentText($card), array_diff_assoc($this->text, $this->textBefore ?? []));
                $updateCard->handle(ArchivedCardResource::actor(), $card, $card->version, $text['title'], $text['description'] === '' ? null : $text['description'], $card->project);

                return true;
            });
        });

        if ($isSaved === true) {
            $this->stopEditing();
        } elseif ($isSaved === false) {
            $this->focus('card-conflict');
        }
    }

    public function keepMyText(BoardTransaction $board, UpdateCard $updateCard): void
    {
        if ($this->textBefore !== null) {
            $this->textBefore = array_merge($this->textBefore, $this->theirText);
            $this->saveText($board, $updateCard);
        }
    }

    public function useTheirText(): void
    {
        if ($this->textBefore !== null) {
            $this->textBefore = array_merge($this->textBefore, $this->theirText);
            $this->text = array_merge($this->text, $this->theirText);
            $this->focus('card-title');
        }
    }

    public function updatedListId(MoveCard $moveCard): void
    {
        $this->attempt('The card could not be moved', fn () => $moveCard->handle(
            ArchivedCardResource::actor(),
            $this->card(),
            BoardList::query()->findOrFail((int) $this->listId),
        ));
    }

    public function updatedProjectId(BoardTransaction $board, UpdateCard $updateCard): void
    {
        $this->attempt('The project was not changed', fn () => $board->run(function () use ($updateCard): void {
            $card = $this->card();
            $project = $this->projectId === '' ? null : $this->projects()->findOrFail((int) $this->projectId);
            $updateCard->handle(ArchivedCardResource::actor(), $card, $card->version, $card->title, $card->description, $project);
        }));
    }

    public function release(ReleaseCard $releaseCard): void
    {
        $this->attempt('The card was not released', fn () => $releaseCard->handle(ArchivedCardResource::actor(), $this->card()));
        $this->focus('card-list');
    }

    public function resumeWebhooks(ResumeCardWebhooks $resumeWebhooks): void
    {
        $this->attempt('The webhooks were not resumed', fn () => $resumeWebhooks->handle(ArchivedCardResource::actor(), $this->card()));
        $this->focus('card-edit');
    }

    public function archive(ArchiveCard $archiveCard): void
    {
        $this->attempt('The card was not archived', fn () => $archiveCard->handle(ArchivedCardResource::actor(), $this->card()));
        $this->focus('card-state');
    }

    public function restore(RestoreCard $restoreCard): void
    {
        $this->attempt('The card was not restored', fn () => $restoreCard->handle(ArchivedCardResource::actor(), $this->card()));
        $this->focus('card-edit');
    }

    public function deleteAction(): Action
    {
        return Action::make('delete')
            ->requiresConfirmation()
            ->modalHeading(fn (): string => "Delete {$this->card()->key}?")
            ->modalDescription('It goes to the trash for '.PurgeTrash::DAYS_KEPT.' days. Until then it can be restored.')
            ->modalSubmitAction(fn (Action $action): Action => $action->label('Delete card')->color('danger'))
            ->action(function (DeleteCard $deleteCard): void {
                $this->attempt('The card was not deleted', fn () => $deleteCard->handle(ArchivedCardResource::actor(), $this->card()));
                $this->focus('card-state');
            });
    }

    public function removeLabel(BoardTransaction $board, SetCardLabels $setLabels, int $labelId): void
    {
        $this->attempt('The label was not removed', fn () => $board->run(function () use ($setLabels, $labelId): void {
            $card = $this->card();
            $setLabels->handle(ArchivedCardResource::actor(), $card, $this->labelNames($card, except: $labelId));
        }));
        $this->focus('card-add-label');
    }

    public function addLabelsAction(): Action
    {
        return Action::make('addLabels')
            ->modalHeading('Add labels')
            ->modalWidth(Width::Large)
            ->modalSubmitActionLabel('Add labels')
            ->schema([
                TagsInput::make('labels')
                    ->placeholder('Type a label')
                    ->helperText('Press Enter after each one. A label that doesn’t exist yet is created.')
                    ->suggestions(fn (): array => Label::query()->orderBy('name')->pluck('name')->all())
                    ->nestedRecursiveRules(['string', 'max:255'])
                    ->required(),
            ])
            ->action(fn (array $data, Action $action, BoardTransaction $board, SetCardLabels $setLabels) => $this->attemptIn(
                $action,
                'The labels were not added',
                fn () => $board->run(function () use ($data, $setLabels): void {
                    $card = $this->card();
                    $setLabels->handle(ArchivedCardResource::actor(), $card, [...$this->labelNames($card), ...array_values($data['labels'])]);
                }),
            ));
    }

    public function addBlockerAction(): Action
    {
        return Action::make('addBlocker')
            ->modalHeading('Add a blocker')
            ->modalDescription(fn (): string => "{$this->card()->key} waits until this card is finished.")
            ->modalWidth(Width::Large)
            ->modalSubmitActionLabel('Add blocker')
            ->schema([
                Select::make('blocker')
                    ->label('Card')
                    ->searchable()
                    ->searchPrompt('Type a title or key')
                    ->getSearchResultsUsing(fn (string $search): array => $this->possibleBlockers()
                        ->whereTitleOrKey(trim($search))
                        ->latest('id')
                        ->limit(20)
                        ->get()
                        ->mapWithKeys(fn (Card $card): array => [$card->id => "{$card->key} {$card->title}"])
                        ->all())
                    ->getOptionLabelUsing(function (mixed $value): ?string {
                        $card = $this->possibleBlockers()->find((int) $value);

                        return $card === null ? null : "{$card->key} {$card->title}";
                    })
                    ->required(),
            ])
            ->action(fn (array $data, Action $action, AddBlocker $addBlocker) => $this->attemptIn($action, 'The blocker was not added', function () use ($data, $addBlocker): void {
                try {
                    $addBlocker->handle(ArchivedCardResource::actor(), $this->card(), $this->possibleBlockers()->findOrFail((int) $data['blocker']));
                } catch (CircularBlockerException $exception) {
                    $inTheWay = Gate::allows('view', $exception->inTheWay) ? $exception->inTheWay->key : 'a card you can’t see';

                    throw ValidationException::withMessages([
                        'mountedActions.0.data.blocker' => Str::ucfirst($inTheWay).' already waits for this card, so neither could ever start.',
                    ]);
                }
            }));
    }

    public function removeBlocker(RemoveBlocker $removeBlocker, int $blockerId): void
    {
        $this->attempt('The blocker was not removed', fn () => $removeBlocker->handle(
            ArchivedCardResource::actor(),
            $this->card(),
            $this->visibleCards()->findOrFail($blockerId),
        ));
        $this->focus('card-add-blocker');
    }

    public function addLinkAction(): Action
    {
        return Action::make('addLink')
            ->modalHeading('Add a link')
            ->modalWidth(Width::Large)
            ->modalSubmitActionLabel('Add link')
            ->schema($this->linkFields())
            ->action(fn (array $data, Action $action, AddLink $addLink) => $this->attemptIn($action, 'The link was not added', fn () => $addLink->handle(
                ArchivedCardResource::actor(),
                $this->card(),
                $data['url'],
                $data['title'],
            )));
    }

    public function editLinkAction(): Action
    {
        return Action::make('editLink')
            ->modalHeading('Edit link')
            ->modalWidth(Width::Large)
            ->modalSubmitActionLabel('Save link')
            ->fillForm(function (array $arguments): array {
                $link = $this->card()->links()->find((int) ($arguments['link'] ?? 0));

                $state = $link?->pullRequestState()?->value;

                return ['url' => $link?->url, 'title' => $link?->title, 'state' => $state, 'stateBefore' => $state, 'before' => $link === null ? '' : $this->describeLink($link)];
            })
            ->schema([
                ...$this->linkFields(),
                Select::make('state')
                    ->options(PullRequestState::class)
                    ->helperText('A new address starts as open, unless you change the state too.')
                    ->native()
                    ->selectablePlaceholder(false)
                    ->required()
                    ->visible(fn (Get $get): bool => $get('stateBefore') !== null),
                Hidden::make('stateBefore'),
                Hidden::make('before'),
            ])
            ->action(fn (array $data, array $arguments, Action $action, BoardTransaction $board, UpdateLink $updateLink, SetPullRequestState $setState) => $this->attemptIn(
                $action,
                'The link was not saved',
                fn () => $board->run(function () use ($data, $arguments, $updateLink, $setState): void {
                    $link = $this->card()->links()->findOrFail((int) ($arguments['link'] ?? 0));

                    if ($this->describeLink($link) !== $data['before']) {
                        $this->mountedActions[0]['data']['before'] = $this->describeLink($link);

                        throw ValidationException::withMessages([
                            'mountedActions.0.data.url' => "Someone changed this link to {$this->describeLink($link)}. Save again to keep yours.",
                        ]);
                    }

                    // Left alone, the state is what it was, now and when the dialog opened. Anything else is a choice to save.
                    $states = [$link->pullRequestState()?->value, $data['stateBefore']];
                    $link = $updateLink->handle(ArchivedCardResource::actor(), $link, $data['url'], $data['title']);
                    $state = $data['state'] ?? null;

                    if ($state instanceof PullRequestState && $states !== [$state->value, $state->value] && $link->pullRequestState() !== null) {
                        $setState->handle(ArchivedCardResource::actor(), $link, $state);
                    }
                }),
            ));
    }

    public function removeLink(RemoveLink $removeLink, int $linkId): void
    {
        $this->attempt('The link was not removed', fn () => $removeLink->handle(ArchivedCardResource::actor(), $this->card()->links()->findOrFail($linkId)));
        $this->focus('card-add-link');
    }

    public function addWatcherAction(): Action
    {
        return Action::make('addWatcher')
            ->modalHeading('Add a watcher')
            ->modalDescription('The agent is woken when someone else comments on this card, if an admin has set up a webhook for it.')
            ->modalWidth(Width::Large)
            ->modalSubmitActionLabel('Add watcher')
            ->schema([
                Select::make('agent')
                    ->options(fn (): array => $this->possibleWatchers($this->card())->pluck('name', 'id')->all())
                    ->native()
                    ->required(),
            ])
            ->action(function (array $data, Action $action, WatchCard $watchCard): void {
                $this->attemptIn($action, 'The watcher was not added', fn () => $watchCard->handle(
                    ArchivedCardResource::actor(),
                    $this->card(),
                    Agent::query()->findOrFail((int) $data['agent']),
                ));
                $this->focus('card-add-watcher', 'card-watchers');
            });
    }

    public function removeWatcher(UnwatchCard $unwatchCard, int $agentId): void
    {
        $this->attempt('The watcher was not removed', fn () => $unwatchCard->handle(ArchivedCardResource::actor(), $this->card(), Agent::query()->findOrFail($agentId)));
        $this->focus('card-add-watcher');
    }

    public function addItem(AddChecklistItem $addItem): void
    {
        $this->focus('card-new-item');
        $this->newItem = trim($this->newItem);
        $this->validate(['newItem' => ['required', 'max:1000']], attributes: ['newItem' => 'item']);

        if ($this->attempt('The item was not added', fn () => $addItem->handle(ArchivedCardResource::actor(), $this->card(), $this->newItem))) {
            $this->newItem = '';
        }
    }

    public function toggleItem(BoardTransaction $board, UpdateChecklistItem $updateItem, int $itemId, bool $isDone): void
    {
        $this->attempt('The item was not changed', fn () => $board->run(function () use ($updateItem, $itemId, $isDone): void {
            $item = $this->card()->checklistItems()->findOrFail($itemId);
            $updateItem->handle(ArchivedCardResource::actor(), $item, $item->text, $isDone);
        }));
    }

    public function startEditingItem(int $itemId): void
    {
        if ($this->itemText !== $this->itemTextBefore) {
            ArchivedCardResource::notifyProblem('You are still editing another item', 'Save or cancel that one first, so its text isn’t lost.');
            $this->focus('card-item-text');

            return;
        }

        $this->attempt('The item can’t be edited', function () use ($itemId): void {
            $item = $this->card()->checklistItems()->findOrFail($itemId);
            $this->editedItemId = $item->id;
            $this->itemText = $this->itemTextBefore = $item->text;
            $this->isItemChanged = false;
            $this->focus('card-item-text');
        });
    }

    public function stopEditingItem(): void
    {
        $itemId = $this->editedItemId;
        $this->reset('editedItemId', 'itemText', 'itemTextBefore', 'isItemChanged');
        $this->resetValidation('itemText');
        $this->focus("card-edit-item-{$itemId}", 'card-new-item');
    }

    /**
     * An item that is gone comes back as a new one, so the typed text isn't lost.
     */
    public function saveItem(BoardTransaction $board, UpdateChecklistItem $updateItem, AddChecklistItem $addItem): void
    {
        if ($this->editedItemId === null) {
            return;
        }

        $this->itemText = trim($this->itemText);
        $this->validate(['itemText' => ['required', 'max:1000']], attributes: ['itemText' => 'item']);

        $isSaved = false;
        $this->attempt('The item was not saved', function () use ($board, $updateItem, $addItem, &$isSaved): void {
            $isSaved = $board->run(function () use ($updateItem, $addItem): bool {
                $card = $this->card();
                $item = $card->checklistItems()->find($this->editedItemId);

                if ($item === null) {
                    $addItem->handle(ArchivedCardResource::actor(), $card, $this->itemText);

                    return true;
                }

                if (! in_array($item->text, [$this->itemTextBefore, $this->itemText], true)) {
                    $this->itemTextBefore = $item->text;
                    $this->isItemChanged = true;

                    return false;
                }

                $updateItem->handle(ArchivedCardResource::actor(), $item, $this->itemText, $item->is_done);

                return true;
            });
        });

        if ($isSaved) {
            $this->stopEditingItem();
        }
    }

    public function removeItem(RemoveChecklistItem $removeItem, int $itemId): void
    {
        $this->attempt('The item was not removed', fn () => $removeItem->handle(ArchivedCardResource::actor(), $this->card()->checklistItems()->findOrFail($itemId)));
        $this->focus('card-new-item');
    }

    public function deleteAttachmentAction(): Action
    {
        return Action::make('deleteAttachment')
            ->requiresConfirmation()
            ->modalHeading(fn (array $arguments): string => 'Delete '.($this->card()->attachments()->find((int) ($arguments['attachment'] ?? 0))->name ?? 'this file').'?')
            ->modalDescription('It can’t be brought back.')
            ->modalSubmitAction(fn (Action $action): Action => $action->label('Delete file')->color('danger'))
            ->action(function (array $arguments, DeleteAttachment $deleteAttachment): void {
                $this->attempt('The file was not deleted', fn () => $deleteAttachment->handle(
                    ArchivedCardResource::actor(),
                    $this->card()->attachments()->findOrFail((int) ($arguments['attachment'] ?? 0)),
                ));
                $this->focus('card-attach', 'card-attachments-heading');
            });
    }

    public function addComment(AddComment $addComment): void
    {
        $this->focus('card-new-comment');
        $this->validate(['newComment' => ['required', 'max:'.self::LONGEST_TEXT]], attributes: ['newComment' => 'comment']);

        if ($this->attempt('Your comment was not posted', fn () => $addComment->handle(ArchivedCardResource::actor(), $this->card(), $this->newComment))) {
            $this->newComment = '';
        }
    }

    public function startEditingComment(int $commentId): void
    {
        if ($this->commentText !== $this->commentTextBefore && $this->card()->comments()->whereKey($this->editedCommentId)->exists()) {
            ArchivedCardResource::notifyProblem('You are still editing another comment', 'Save or cancel that one first, so its text isn’t lost.');
            $this->focus('card-comment-text');

            return;
        }

        $this->attempt('The comment can’t be edited', function () use ($commentId): void {
            $comment = $this->card()->comments()->findOrFail($commentId);
            Gate::authorize('update', $comment);
            $this->editedCommentId = $comment->id;
            $this->commentText = $this->commentTextBefore = $comment->body;
            $this->focus('card-comment-text');
        });
    }

    public function stopEditingComment(): void
    {
        $commentId = $this->editedCommentId;
        $this->reset('editedCommentId', 'commentText', 'commentTextBefore');
        $this->resetValidation('commentText');
        $this->focus("card-edit-comment-{$commentId}", 'card-new-comment');
    }

    public function saveComment(UpdateComment $updateComment): void
    {
        if ($this->editedCommentId === null) {
            return;
        }

        $this->validate(['commentText' => ['required', 'max:'.self::LONGEST_TEXT]], attributes: ['commentText' => 'comment']);

        if ($this->attempt('Your comment was not saved', fn () => $updateComment->handle(
            ArchivedCardResource::actor(),
            $this->card()->comments()->findOrFail($this->editedCommentId),
            $this->commentText,
        ))) {
            $this->stopEditingComment();
        }
    }

    public function deleteCommentAction(): Action
    {
        return Action::make('deleteComment')
            ->requiresConfirmation()
            ->modalHeading('Delete your comment?')
            ->modalDescription('It can’t be brought back.')
            ->modalSubmitAction(fn (Action $action): Action => $action->label('Delete comment')->color('danger'))
            ->action(function (array $arguments, DeleteComment $deleteComment): void {
                $this->attempt('The comment was not deleted', fn () => $deleteComment->handle(
                    ArchivedCardResource::actor(),
                    $this->card()->comments()->findOrFail((int) ($arguments['comment'] ?? 0)),
                ));
                $this->focus('card-new-comment');
            });
    }

    public function showTimeline(string $kind): void
    {
        $this->timeline = in_array($kind, ['comments', 'activity'], true) ? $kind : 'all';
        $this->shown = self::ENTRIES_AT_A_TIME;
    }

    public function showOlder(): void
    {
        $this->shown += self::ENTRIES_AT_A_TIME;
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $card = $this->card();
        $card->load(['list', 'project', 'claimant', 'labels' => fn ($labels) => $labels->orderBy('name')]);

        $this->listId = (string) $card->list_id;
        $this->projectId = (string) $card->project_id;
        $this->theirText = $this->conflicts($card);

        $blockers = $card->blockers()->withTrashed()->with(['list', 'project'])->orderBy('cards.id')->get();
        $access = ArchivedCardResource::actor()->projectAccess();
        $isLimited = $access->isLimited();
        $isUnfinished = $card->isUnfinished();
        $counts = [
            'comments' => $card->comments()->count(),
            'activity' => $this->activities($card)->count(),
        ];
        $entries = $this->entries($card);
        [$pullRequests, $links] = $card->links()->orderBy('id')->get()->partition(fn (CardLink $link): bool => $link->pullRequestState() !== null);

        return [
            'card' => $card,
            'canUpdate' => Gate::allows('update', $card),
            'actor' => ArchivedCardResource::actor(),
            'canComment' => Gate::allows('comment', $card),
            'canRestore' => Gate::allows('restore', $card),
            'canResumeWebhooks' => Gate::allows('resumeWebhooks', $card),
            'canDelete' => Gate::allows('delete', $card),
            'offBoard' => $card->isOnBoard() ? null : $this->lastEvent($card, $card->trashed() ? ActivityEvent::CardDeleted : ActivityEvent::CardArchived),
            'claimedAt' => $card->isClaimed() ? $this->lastEvent($card, ActivityEvent::CardClaimed)?->created_at : null,
            'editor' => $this->theirText === [] ? null : $this->lastEditor($card),
            'lists' => BoardList::query()->ordered()->pluck('name', 'id'),
            'projects' => $this->projects()->pluck('name', 'id')->when($card->project, fn (Collection $names, Project $project) => $names->put($project->id, $project->name)),
            'isLimited' => $isLimited,
            'blockers' => $blockers->filter(fn (Card $blocker): bool => $access->allows($blocker->project_id)),
            'hiddenBlockers' => $blockers->filter(fn (Card $blocker): bool => $blocker->isUnfinished() && ! $access->allows($blocker->project_id))->count(),
            'blocks' => ! $isUnfinished ? new Collection : $card->blocks()->visibleTo(ArchivedCardResource::actor())->onBoard()->with(['list', 'project'])->orderBy('cards.id')->get(),
            'hiddenBlocks' => $isUnfinished && $isLimited ? $card->blocks()->onBoard()->count() - $card->blocks()->visibleTo(ArchivedCardResource::actor())->onBoard()->count() : 0,
            'pullRequests' => $pullRequests,
            'links' => $links,
            'watchers' => $card->watchers()->get(),
            'canAddWatcher' => Gate::allows('comment', $card) && $this->possibleWatchers($card)->exists(),
            'attachments' => $card->attachments()->with('uploader')->orderBy('id')->get(),
            'items' => $card->checklistItems()->orderBy('id')->get(),
            'counts' => ['all' => array_sum($counts), ...$counts],
            'entries' => $entries,
            'markdown' => new MarkdownPage,
            'hiddenKeys' => $isLimited ? $this->hiddenKeys($entries) : new Collection,
        ];
    }

    /**
     * @return Builder<Card>
     */
    private function visibleCards(): Builder
    {
        return Card::withTrashed()->visibleTo(ArchivedCardResource::actor());
    }

    private function card(): Card
    {
        return $this->visibleCards()->findOrFail($this->cardId);
    }

    /**
     * @return Builder<Card>
     */
    private function possibleBlockers(): Builder
    {
        return Card::query()->visibleTo(ArchivedCardResource::actor())->onBoard()->whereKeyNot($this->cardId);
    }

    /**
     * @return Builder<Agent>
     */
    private function possibleWatchers(Card $card): Builder
    {
        return Agent::query()->whereKeyNot($card->watchers()->allRelatedIds()->all())->orderBy('name');
    }

    /**
     * @return Builder<Project>
     */
    private function projects(): Builder
    {
        return Project::query()->visibleTo(ArchivedCardResource::actor())->whereNull('archived_at')->orderBy('name');
    }

    /**
     * @return array{title: string, description: string}
     */
    private function currentText(Card $card): array
    {
        return ['title' => $card->title, 'description' => (string) $card->description];
    }

    /**
     * The current text of every field that the person and someone else both changed.
     *
     * @return array<string, string>
     */
    private function conflicts(Card $card): array
    {
        if ($this->textBefore === null) {
            return [];
        }

        $current = $this->currentText($card);
        $mine = array_diff_assoc($this->text, $this->textBefore);

        return array_intersect_key(array_diff_assoc($current, $this->textBefore, $this->text), $mine);
    }

    /**
     * Comments show up themselves, so adding one isn't listed as well.
     *
     * @return Builder<Activity>
     */
    private function activities(Card $card): Builder
    {
        return $card->activities()->getQuery()->where('event', '!=', ActivityEvent::CommentAdded);
    }

    private function lastEvent(Card $card, ActivityEvent $event): ?Activity
    {
        return $card->activities()->where('event', $event)->latest('id')->first();
    }

    /**
     * Who last changed the text that the person is also changing.
     */
    private function lastEditor(Card $card): ?string
    {
        return $card->activities()
            ->where('event', ActivityEvent::CardEdited)
            ->latest('id')
            ->limit(20)
            ->get()
            ->first(fn (Activity $edit): bool => array_intersect(
                explode(', ', (string) ($edit->properties['changed'] ?? '')),
                array_keys($this->theirText),
            ) !== [])
            ?->actor_name;
    }

    /**
     * @return list<string>
     */
    private function labelNames(Card $card, ?int $except = null): array
    {
        return array_values($card->labels()->whereKeyNot($except)->get()->map(fn (Label $label): string => $label->name)->all());
    }

    /**
     * The newest comments and activity, oldest first, and always the comment being edited.
     *
     * @return Collection<int, Comment|Activity>
     */
    private function entries(Card $card): Collection
    {
        $comments = $this->timeline === 'activity' ? [] : $card->comments()->with('author')->latest('id')->limit($this->shown)->get();
        $activities = $this->timeline === 'comments' ? [] : $this->activities($card)->latest('id')->limit($this->shown)->get();

        $newest = (new Collection([...$comments, ...$activities]))
            ->sortBy([
                fn (Comment|Activity $a, Comment|Activity $b): int => $a->created_at <=> $b->created_at,
                fn (Comment|Activity $a, Comment|Activity $b): int => $a->id <=> $b->id,
            ])
            ->take(-$this->shown)
            ->values();
        $edited = $this->editedCommentId === null ? null : $card->comments()->with('author')->find($this->editedCommentId);

        return $edited === null || $newest->contains(fn (Comment|Activity $entry): bool => $entry->is($edited))
            ? $newest
            : $newest->prepend($edited);
    }

    /**
     * The keys of blockers in the activity that the person may not see.
     *
     * @param  Collection<int, Comment|Activity>  $entries
     * @return Collection<int, string>
     */
    private function hiddenKeys(Collection $entries): Collection
    {
        $id = fn (string $key): int => (int) Str::afterLast($key, '-');
        $keys = $entries
            ->filter(fn (Comment|Activity $entry): bool => $entry instanceof Activity && isset($entry->properties['blocker']))
            ->map(fn (Comment|Activity $entry): string => (string) $entry->properties['blocker'])
            ->unique();
        $visible = $this->visibleCards()->whereKey($keys->map($id))->pluck('id');

        return $keys->reject(fn (string $key): bool => $visible->contains($id($key)))->values();
    }

    /**
     * @return list<TextInput>
     */
    private function linkFields(): array
    {
        return [
            TextInput::make('url')
                ->label('Address')
                ->placeholder('https://example.com')
                ->required()
                ->maxLength(2000)
                ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                    try {
                        new CardLink(['url' => is_string($value) ? $value : '']);
                    } catch (InvalidLinkException $exception) {
                        $fail($exception->getMessage());
                    }
                }),
            TextInput::make('title')
                ->label('Text to show')
                ->trim()
                ->placeholder('The address, or “repo #12”')
                ->maxLength(255),
        ];
    }

    private function describeLink(CardLink $link): string
    {
        $state = $link->pullRequestState();

        return ($link->title === null ? $link->url : "“{$link->title}” ({$link->url})").($state === null ? '' : ", marked as {$state->value}");
    }

    private function focus(string $id, string $otherwise = ''): void
    {
        $this->js('(document.getElementById('.Js::from($id).') ?? document.getElementById('.Js::from($otherwise).'))?.focus()');
    }

    /**
     * Someone else can change the card while a person looks at it.
     *
     * @param  Closure(): mixed  $change
     */
    private function attempt(string $problem, Closure $change): bool
    {
        try {
            $change();

            return true;
        } catch (LimitReachedException $exception) {
            ArchivedCardResource::notifyProblem($problem, $exception->getMessage());

            return false;
        } catch (ModelNotFoundException|AuthorizationException) {
            ArchivedCardResource::notifyProblem($problem, self::CARD_CHANGED);

            return false;
        }
    }

    /**
     * Leaves the dialog open when the change fails, so what was typed isn't lost.
     *
     * @param  Closure(): mixed  $change
     */
    private function attemptIn(Action $dialog, string $problem, Closure $change): void
    {
        if (! $this->attempt($problem, $change)) {
            $dialog->halt();
        }
    }
}
