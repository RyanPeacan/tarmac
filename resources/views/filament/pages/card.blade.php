@php
    $unfinished = $blockers->filter(fn ($blocker) => $blocker->isUnfinished());
    $blockerNames = $unfinished->pluck('key');

    if ($hiddenBlockers > 0) {
        $blockerNames->push($hiddenBlockers === 1 ? 'a card you can’t see' : "{$hiddenBlockers} cards you can’t see");
    }

    $isBlocked = $card->isOnBoard() && $blockerNames->isNotEmpty();
    $isEditing = $textBefore !== null;
    $isProjectArchived = ! $card->trashed() && $card->archived_at === null && $card->project?->isArchived();
    $state = match (true) {
        $card->trashed() => 'In the trash',
        $card->archived_at !== null => 'Archived',
        $isProjectArchived => 'Project archived',
        default => null,
    };
@endphp

<x-filament-panels::page>
    <div class="card-page" x-data="card" x-on:beforeunload.window="warnBeforeLeaving($event)" x-on:dragover.window="dragOver($event)" x-on:dragleave.window="isDragging = isDragging && $event.relatedTarget !== null" x-on:drop.window="drop($event)" x-on:paste.window="paste($event)">
        @include('filament.pages.board.icons')

        <nav class="card-crumbs" aria-label="Breadcrumb">
            <a href="{{ \App\Filament\Pages\Board::getUrl() }}" x-bind:href="boardUrl"><x-board-icon name="back" /> Board</a>
            <span aria-hidden="true">/</span>
            <span>{{ $state ?? $card->list->name }}</span>
            <span aria-hidden="true">/</span>
            <span class="board-card-key" aria-current="page">{{ $card->key }}</span>
        </nav>

        <div class="card-banner is-problem" role="alert" tabindex="-1" x-ref="gone" x-show="isGone" x-cloak wire:ignore>
            <x-board-icon name="warning" />
            <div>
                <p class="card-banner-title">This card can’t be found any more</p>
                <p>It was deleted for good, or you no longer have access to it. Copy anything you still need from this page before you leave.</p>
            </div>
        </div>

        @if ($theirText !== [])
            <section id="card-conflict" class="card-banner is-warning" role="alert" tabindex="-1" wire:key="conflict">
                <x-board-icon name="warning" />
                <div>
                    <p class="card-banner-title">{{ $editor ?? 'Someone' }} changed the {{ implode(' and the ', array_keys($theirText)) }} while you were editing</p>
                    <p>Your text is still below and isn’t saved yet. This is what the card says now:</p>
                    @foreach ($theirText as $field => $text)
                        <div class="card-their-text" tabindex="0" role="group" aria-label="Their {{ $field }}">{{ $text === '' ? '(empty)' : $text }}</div>
                    @endforeach
                    <div class="card-banner-actions">
                        <button type="button" class="board-btn is-danger" wire:click="keepMyText">Save mine instead</button>
                        <button type="button" class="board-btn is-primary" wire:click="useTheirText">Use theirs</button>
                    </div>
                </div>
            </section>
        @endif

        @if ($state !== null)
            <section id="card-state" class="card-banner is-note" tabindex="-1" wire:key="state">
                <x-board-icon :name="$card->trashed() ? 'trash' : 'archive'" />
                <div>
                    <p class="card-banner-title">
                        @if ($isProjectArchived)
                            This card’s project is archived
                        @else
                            This card is {{ $card->trashed() ? 'in the trash' : 'archived' }}
                        @endif
                    </p>
                    <p>
                        @if ($isProjectArchived)
                            It is off the board and can’t be changed until {{ $card->project->name }} is restored.
                        @else
                            {{ $card->trashed() ? 'Deleted' : 'Archived' }}{{ $offBoard?->actor_name ? " by {$offBoard->actor_name}" : '' }}
                            {{ ($card->deleted_at ?? $card->archived_at)->diffForHumans() }}.
                            It is off the board and can’t be changed until it is restored.
                            @if ($card->trashed())
                                It is gone for good {{ trans_choice('{0} today|{1} in :count day|[2,*] in :count days', $card->daysLeftInTrash()) }}.
                            @endif
                            @if (! $canRestore)
                                Its project, {{ $card->project?->name }}, is archived and has to be restored first.
                            @endif
                        @endif
                    </p>
                    @if ($canRestore)
                        <div class="card-banner-actions">
                            <button type="button" class="board-btn is-primary" wire:click="restore"><x-board-icon name="restore" /> Restore to {{ $card->list->name }}</button>
                        </div>
                    @endif
                </div>
            </section>
        @elseif ($isBlocked)
            <section class="card-banner is-problem" wire:key="blocked">
                <x-board-icon name="blocked" />
                <div>
                    <p class="card-banner-title">Blocked by {{ $blockerNames->join(', ', ' and ') }}</p>
                    <p>
                        Agents skip this card until {{ $blockerNames->count() + max(0, $hiddenBlockers - 1) === 1 ? 'that card is' : 'those cards are' }} finished.
                        @foreach ($unfinished as $blocker)
                            <a href="{{ \App\Filament\Pages\ShowCard::getUrl(['cardKey' => $blocker->key]) }}">{{ $blocker->key }}: {{ Str::limit($blocker->title, 80) }}</a>{{ $loop->last ? '' : ',' }}
                        @endforeach
                    </p>
                </div>
            </section>
        @endif

        @if ($card->isOnBoard() && $card->webhooks_paused_at !== null)
            <section class="card-banner is-problem" wire:key="webhooks-paused">
                <x-board-icon name="bell-off" />
                <div>
                    <p class="card-banner-title">Webhooks are paused for this card</p>
                    <p>
                        It caused {{ config('tarmac.card_webhook_limit') }} deliveries in 24 hours, so it wakes nobody any more. Agents may be waking each other.
                        {{ $canResumeWebhooks ? 'Check the activity before you resume them.' : 'An admin can resume them.' }}
                    </p>
                    @if ($canResumeWebhooks)
                        <div class="card-banner-actions">
                            <button type="button" class="board-btn is-primary" wire:click="resumeWebhooks">Resume webhooks</button>
                        </div>
                    @endif
                </div>
            </section>
        @endif

        <div class="card-grid">
            <div class="card-main">
                <section class="card-surface" aria-label="Card">
                    @if ($isEditing)
                        <form class="card-form" wire:submit="saveText" wire:key="text-form">
                            <h1 class="fi-sr-only">Edit {{ $card->key }}</h1>
                            <div class="card-field">
                                <label for="card-title">Title</label>
                                <input id="card-title" type="text" class="card-input" wire:model="text.title" data-saved="{{ $textBefore['title'] }}" maxlength="255" required @error('text.title') aria-invalid="true" aria-describedby="card-title-error" @enderror>
                                @error('text.title') <p id="card-title-error" class="card-error">{{ $message }}</p> @enderror
                            </div>
                            <div class="card-field">
                                <label for="card-description">Description <small>You can use Markdown</small></label>
                                <textarea id="card-description" class="card-input is-code" rows="10" wire:model="text.description" data-saved="{{ $textBefore['description'] }}" @error('text.description') aria-invalid="true" aria-describedby="card-description-error" @enderror></textarea>
                                @error('text.description') <p id="card-description-error" class="card-error">{{ $message }}</p> @enderror
                            </div>
                            <div class="card-form-actions">
                                <button type="button" class="board-btn" wire:click="stopEditing">Cancel</button>
                                <button type="submit" class="board-btn is-primary">Save changes</button>
                            </div>
                        </form>
                    @else
                        <header class="card-head" wire:key="text-head">
                            <div class="card-head-top">
                                <span class="board-card-key">{{ $card->key }}</span>
                                @if ($state)
                                    <span class="card-badge">{{ $state }}</span>
                                @else
                                    <span class="card-badge" data-color="{{ $card->list->color->value }}"><span class="board-dot"></span>{{ $card->list->name }}</span>
                                @endif
                                <div class="card-head-actions">
                                    @if ($canUpdate)
                                        <button type="button" id="card-edit" class="board-btn" wire:click="startEditing"><x-board-icon name="edit" /> Edit</button>
                                        <button type="button" class="board-text-btn" wire:click="archive"><x-board-icon name="archive" /> Archive</button>
                                    @endif
                                    @if ($canDelete)
                                        <button type="button" class="board-text-btn" wire:click="mountAction('delete')"><x-board-icon name="trash" /> Delete</button>
                                    @endif
                                </div>
                            </div>
                            <h1>{{ $card->title }}</h1>
                        </header>
                        <section aria-labelledby="card-description-heading" wire:key="text-description">
                            <div class="card-label-row">
                                <h2 id="card-description-heading" class="card-label">Description</h2>
                                @if ($canUpdate)
                                    <button type="button" class="board-text-btn" wire:click="startEditing('description')"><x-board-icon name="edit" /> Edit description</button>
                                @endif
                            </div>
                            @if (blank($card->description))
                                <p class="card-quiet">No description.</p>
                            @else
                                <div class="card-prose">{{ $markdown->toHtml($card->description) }}</div>
                            @endif
                        </section>
                    @endif

                    @include('filament.pages.card.checklist')
                    @include('filament.pages.card.attachments')
                </section>

                @include('filament.pages.card.timeline')
            </div>

            @include('filament.pages.card.sidebar')
        </div>
    </div>

    @vite('resources/js/card.js')
</x-filament-panels::page>
