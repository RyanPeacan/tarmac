@php
    $isFiltered = $filters !== [];
    $selects = [
        'project' => ['All projects', $projects->pluck('name', 'id')],
        'label' => ['All labels', $labels],
        'agent' => ['All agents', $agents],
    ];
@endphp

<x-filament-panels::page>
    <div class="board" x-data="board" x-on:start="startDrag()" x-on:end="endDrag()">
        @include('filament.pages.board.icons')

        <h1 class="fi-sr-only">Board</h1>
        <p class="fi-sr-only" role="status" x-text="announcement" wire:ignore></p>

        <div class="board-phone-bar">
            <button
                type="button"
                @class(['board-btn', 'is-active' => $isFiltered])
                x-on:click="filtersOpen = ! filtersOpen"
                x-bind:aria-expanded="filtersOpen"
                aria-controls="board-filters"
            >
                <x-board-icon name="filter" />
                Filters{{ $isFiltered ? ' ('.count($filters).')' : '' }}
            </button>
            @if ($canAddCards)
                {{ $this->newCardAction }}
            @endif
        </div>

        <div class="board-toolbar" x-bind:class="{ 'is-open': filtersOpen }">
            <div id="board-filters" class="board-filters" role="group" aria-label="Filters">
                @foreach ($selects as $name => [$everything, $options])
                    <select wire:model.live="{{ $name }}" wire:key="filter-{{ $name }}" aria-label="Filter by {{ $name }}" @class(['board-select', 'is-active' => isset($filters[$name])])>
                        <option value="">{{ $everything }}</option>
                        @if (isset($filters[$name]) && ! $options->has((int) $this->{$name}))
                            <option value="{{ $this->{$name} }}">{{ $filters[$name] }}</option>
                        @endif
                        @foreach ($options as $id => $option)
                            <option value="{{ $id }}">{{ $option }}</option>
                        @endforeach
                    </select>
                @endforeach
                <div class="board-search">
                    <x-board-icon name="search" />
                    <input type="search" wire:model.live.debounce.300ms="search" aria-label="Search by title or key" placeholder="Search title or key…" maxlength="255">
                </div>
            </div>
            <div class="board-toolbar-end">
                @if ($working->isNotEmpty())
                    <p class="board-working">
                        <span class="board-pulse" aria-hidden="true"></span>
                        {{ trans_choice('{1} :count agent working|[2,*] :count agents working', $agents->count()) }}
                        ({{ trans_choice('{1} :count card|[2,*] :count cards', $working->count()) }})
                    </p>
                @endif
                @if ($canAddCards)
                    {{ $this->newCardAction }}
                @endif
            </div>
        </div>

        @if ($isFiltered)
            <div class="board-active-filters">
                <p role="status">Showing {{ $matches->sum() }} of {{ trans_choice('{1} :count card|[0,*] :count cards', $totals->sum()) }}</p>
                @foreach ($filters as $name => $description)
                    <button type="button" class="board-chip" wire:key="chip-{{ $name }}" wire:click="$set('{{ $name }}', '')" aria-label="Remove filter {{ $description }}">
                        <span>{{ $description }}</span>
                        <x-board-icon name="close" />
                    </button>
                @endforeach
                <button type="button" class="board-text-btn" wire:click="clearFilters">Clear all filters</button>
            </div>
        @endif

        @if ($lists->isEmpty())
            <div class="board-empty board-no-lists">
                <strong>The board has no lists yet</strong>
                @if ($canManageLists)
                    <x-filament::link :href="\App\Filament\Resources\BoardLists\BoardListResource::getUrl()">Add the first list</x-filament::link>
                @else
                    <span>An admin can add them.</span>
                @endif
            </div>
        @else
            <nav class="board-tabs" aria-label="Lists" x-ref="tabs">
                @foreach ($lists as $list)
                    <button type="button" wire:key="tab-{{ $list->id }}" data-color="{{ $list->color->value }}" x-on:click="showList({{ $loop->index }})" x-bind:aria-current="activeList === {{ $loop->index }}">
                        {{ $list->name }}
                        <span>{{ $matches->get($list->id, 0) }}</span>
                    </button>
                @endforeach
            </nav>

            <div class="board-lists" x-ref="lists" x-on:scroll.passive="syncActiveList()">
                @foreach ($lists as $list)
                    @php
                        $total = $totals->get($list->id, 0);
                        $matching = $matches->get($list->id, 0);
                        $listCards = $cards[$list->id];
                        $here = $working->where('list_id', $list->id)->countBy('claimant.name')->sortKeys();
                    @endphp

                    <section class="board-list" wire:key="list-{{ $list->id }}" data-list="{{ $list->id }}" data-name="{{ $list->name }}" data-color="{{ $list->color->value }}" aria-labelledby="list-name-{{ $list->id }}">
                        <header class="board-list-head">
                            <span class="board-list-pip" aria-hidden="true"></span>
                            <h2 id="list-name-{{ $list->id }}">{{ $list->name }}</h2>
                            <span class="board-list-count">{{ $isFiltered ? "{$matching} / {$total}" : $total }}<span class="fi-sr-only"> {{ Str::plural('card', $total) }}</span></span>
                            @if ($canManageLists)
                                <x-filament::dropdown placement="bottom-end" wire:key="list-menu-{{ $list->id }}" class="board-list-menu">
                                    <x-slot name="trigger">
                                        <button type="button" class="board-icon-btn" aria-label="Settings for {{ $list->name }}">
                                            <x-board-icon name="dots" />
                                        </button>
                                    </x-slot>
                                    <x-filament::dropdown.list>
                                        <x-filament::dropdown.list.item icon="heroicon-o-pencil" wire:click="mountAction('editList', { list: {{ $list->id }} })" x-on:click="close">Edit list</x-filament::dropdown.list.item>
                                        <x-filament::dropdown.list.item icon="heroicon-o-trash" color="danger" wire:click="mountAction('deleteList', { list: {{ $list->id }} })" x-on:click="close">Delete list</x-filament::dropdown.list.item>
                                    </x-filament::dropdown.list>
                                </x-filament::dropdown>
                            @endif
                            <p class="board-list-cue">
                                @if ($list->is_finished)
                                    <span class="is-finished"><x-board-icon name="finished" /> Finished</span>
                                @endif
                                @if ($here->isNotEmpty())
                                    <span>{{ $here->map(fn ($count, $name) => $count > 1 ? "{$name} ({$count} cards)" : $name)->join(', ') }}</span>
                                @endif
                            </p>
                        </header>

                        {{-- Without the brackets, Livewire looks for dropCard on the server. --}}
                        <div
                            class="board-list-body"
                            wire:sort.ghost="(dropCard)"
                            wire:sort:group-id="{{ $list->id }}"
                            wire:sort:config="{ delay: 250, delayOnTouchOnly: true, touchStartThreshold: 5 }"
                            wire:sort:group="cards"
                        >
                            @foreach ($listCards as $card)
                                @include('filament.pages.board.card')
                            @endforeach

                            @if ($matching === 0)
                                <div class="board-empty" wire:key="empty-{{ $list->id }}">
                                    @if ($total > 0)
                                        <x-board-icon name="filter" />
                                        <strong>No cards match these filters</strong>
                                        <span>{{ trans_choice('{1} :count card is hidden.|[2,*] :count cards are hidden.', $total) }}</span>
                                        <button type="button" class="board-btn" wire:click="clearFilters">Clear filters</button>
                                    @else
                                        <strong>No cards here</strong>
                                        <span>{{ $canAddCards ? 'Add a card below or drag one here.' : 'Drag a card here.' }}</span>
                                    @endif
                                </div>
                            @elseif ($matching > $listCards->count())
                                <button type="button" class="board-more" wire:key="more-{{ $list->id }}" wire:click="showMore({{ $list->id }})">
                                    Show {{ min($cardsAtATime, $matching - $listCards->count()) }} more
                                    <span class="fi-sr-only">cards in {{ $list->name }}</span>
                                </button>
                            @endif
                        </div>

                        @if ($canAddCards)
                            <footer class="board-list-foot" x-data="quickAdd({{ $list->id }})" data-project="{{ $projectForNewCards }}">
                                <button type="button" class="board-text-btn" x-show="! isOpen" x-ref="open" x-on:click="open()">
                                    <x-board-icon name="plus" />
                                    Add card<span class="fi-sr-only"> to {{ $list->name }}</span>
                                </button>
                                <form x-show="isOpen" x-cloak x-on:submit.prevent="submit()" x-on:keydown.escape.stop="close()">
                                    <input type="text" x-ref="title" x-model="title" required maxlength="255" aria-label="Title of the new card in {{ $list->name }}" aria-describedby="new-card-count-{{ $list->id }}" placeholder="What needs doing?" autocomplete="off">
                                    <p id="new-card-count-{{ $list->id }}" class="board-title-count" wire:ignore><span x-text="title.length">0</span> / 255<span class="fi-sr-only"> characters used</span></p>
                                    @if ($projects->isNotEmpty())
                                        <select class="board-select" x-model="project" aria-label="Project of the new card">
                                            @unless ($access->isLimited())
                                                <option value="">No project</option>
                                            @endunless
                                            @foreach ($projects as $project)
                                                <option value="{{ $project->id }}">{{ $project->name }}</option>
                                            @endforeach
                                        </select>
                                    @endif
                                    <div class="board-add-actions">
                                        <button type="submit" class="board-btn is-primary" x-bind:disabled="isSaving">Add</button>
                                        <button type="button" class="board-btn" x-on:click="close()">Cancel</button>
                                    </div>
                                </form>
                            </footer>
                        @endif
                    </section>
                @endforeach
            </div>

            <div class="board-menu-backdrop" x-show="menu" x-cloak x-on:click="menu = null"></div>
            <div
                class="board-menu"
                role="dialog"
                aria-modal="true"
                aria-labelledby="board-menu-title"
                x-ref="menu"
                x-show="menu"
                x-cloak
                x-trap="menu !== null"
                x-on:keydown.escape.window="menu = null"
                x-on:keydown.down.prevent="$focus.wrap().next()"
                x-on:keydown.up.prevent="$focus.wrap().previous()"
            >
                <header>
                    <div>
                        <p id="board-menu-title" class="board-menu-title">Move to…</p>
                        <p class="board-card-key" x-text="menu && `${menu.key} · ${menu.listName}`"></p>
                    </div>
                    <button type="button" class="board-icon-btn" aria-label="Close" x-on:click="menu = null"><x-board-icon name="close" /></button>
                </header>
                <div class="board-menu-group" role="group" aria-label="Order in this list">
                    <p x-text="menu && `Order in ${menu.listName}`"></p>
                    <button type="button" x-on:click="move('top')">Top</button>
                    <button type="button" x-on:click="move('up')" x-bind:disabled="! menu?.hasPrevious">Up</button>
                    <button type="button" x-on:click="move('down')" x-bind:disabled="! menu?.hasNext">Down</button>
                    <button type="button" x-on:click="move('bottom')">Bottom</button>
                </div>
                <div class="board-menu-group" role="group" aria-label="Move to another list">
                    <p>Move to another list</p>
                    @foreach ($lists as $list)
                        <button type="button" wire:key="menu-{{ $list->id }}" data-color="{{ $list->color->value }}" x-bind:disabled="menu?.listId === {{ $list->id }}" x-on:click="moveToList({{ $list->id }}, $el.dataset.name)" data-name="{{ $list->name }}">
                            <span class="board-dot"></span>
                            <span>{{ $list->name }}</span>
                            <small>{{ $list->is_finished ? 'Finished · ' : '' }}{{ $totals->get($list->id, 0) }}</small>
                        </button>
                    @endforeach
                </div>
            </div>
        @endif
    </div>

    @vite('resources/js/board.js')
</x-filament-panels::page>
