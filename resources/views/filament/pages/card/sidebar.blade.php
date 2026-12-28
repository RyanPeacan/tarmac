@php
    use App\Filament\Pages\ShowCard;

    $place = fn ($other) => match (true) {
        $other->trashed() => 'Deleted',
        ! $other->isOnBoard() => 'Archived',
        default => $other->list->name,
    };
@endphp

<aside class="card-side" aria-label="Details">
    @if ($card->isOnBoard())
        <section>
            <h2 class="card-label">Claimed by</h2>
            @if ($card->isClaimed())
                <div class="card-claim">
                    <span class="card-avatar is-agent" aria-hidden="true">{{ Str::upper(Str::substr($card->claimant?->name ?? '?', 0, 1)) }}</span>
                    <p>
                        <strong>{{ $card->claimant?->name }}</strong>
                        @if ($claimedAt)
                            <span class="card-mono">for {{ $claimedAt->diffForHumans(syntax: true) }}</span>
                        @endif
                        <span class="card-mono">active {{ $card->claim_active_at->diffForHumans(short: true) }}</span>
                    </p>
                    @if ($canUpdate)
                        <button type="button" class="board-btn" wire:click="release">Release</button>
                    @endif
                </div>
            @elseif ($isBlocked)
                <p class="card-waiting"><x-board-icon name="blocked" /> Waiting on {{ $blockerNames->join(', ', ' and ') }}.</p>
            @else
                <p class="card-quiet">No agent</p>
            @endif
        </section>
    @endif

    <section>
        <label class="card-label" for="card-list">List</label>
        <select id="card-list" class="board-select" wire:model="listId" data-saved="{{ $listId }}" x-on:pointerdown="isUsingKeys = false" x-on:keydown="isUsingKeys = true" x-on:change="isUsingKeys || saveChoice($el)" x-on:blur="saveChoice($el)" @disabled(! $canUpdate)>
            @foreach ($lists as $id => $name)
                <option value="{{ $id }}">{{ $name }}</option>
            @endforeach
        </select>
    </section>

    <section>
        <label class="card-label" for="card-project">Project</label>
        <select id="card-project" class="board-select" wire:model="projectId" data-saved="{{ $projectId }}" x-on:pointerdown="isUsingKeys = false" x-on:keydown="isUsingKeys = true" x-on:change="isUsingKeys || saveChoice($el)" x-on:blur="saveChoice($el)" @disabled(! $canUpdate)>
            @unless ($isLimited)
                <option value="">No project</option>
            @endunless
            @foreach ($projects as $id => $name)
                <option value="{{ $id }}">{{ $name }}</option>
            @endforeach
        </select>
    </section>

    <section>
        <h2 class="card-label">Labels</h2>
        <div class="card-labels">
            @foreach ($card->labels as $label)
                <span class="board-label" data-color="{{ $label->color->value }}" wire:key="label-{{ $label->id }}">
                    {{ $label->name }}
                    @if ($canUpdate)
                        <button type="button" wire:click="removeLabel({{ $label->id }})" aria-label="Remove label {{ $label->name }}"><x-board-icon name="close" /></button>
                    @endif
                </span>
            @endforeach
            @if ($canUpdate)
                <button type="button" id="card-add-label" class="board-text-btn" wire:click="mountAction('addLabels')"><x-board-icon name="plus" /> Add<span class="fi-sr-only"> labels</span></button>
            @elseif ($card->labels->isEmpty())
                <p class="card-quiet">None</p>
            @endif
        </div>
    </section>

    <section>
        <h2 class="card-label">Blockers</h2>
        @if ($blockers->isNotEmpty() || $hiddenBlockers || $blocks->isNotEmpty() || $hiddenBlocks)
            <ul class="card-others">
                @foreach ($blockers as $blocker)
                    <li wire:key="blocker-{{ $blocker->id }}" @class(['is-blocking' => $blocker->isUnfinished()])>
                        <a href="{{ ShowCard::getUrl(['cardKey' => $blocker->key]) }}" title="{{ $blocker->title }}">{{ $blocker->isUnfinished() ? 'Blocked by' : 'Was blocked by' }} <strong>{{ $blocker->key }}</strong></a>
                        <span class="card-badge">{{ $place($blocker) }}</span>
                        @if ($canUpdate)
                            <button type="button" class="board-icon-btn" wire:click="removeBlocker({{ $blocker->id }})" aria-label="Remove blocker {{ $blocker->key }}"><x-board-icon name="close" /></button>
                        @endif
                    </li>
                @endforeach
                @if ($hiddenBlockers)
                    <li class="is-blocking" wire:key="hidden-blockers"><span>Blocked by {{ $hiddenBlockers === 1 ? 'a card you can’t see' : "{$hiddenBlockers} cards you can’t see" }}</span></li>
                @endif
                @foreach ($blocks as $blocked)
                    <li wire:key="blocks-{{ $blocked->id }}">
                        <a href="{{ ShowCard::getUrl(['cardKey' => $blocked->key]) }}" title="{{ $blocked->title }}">Blocks <strong>{{ $blocked->key }}</strong></a>
                        <span class="card-badge">{{ $place($blocked) }}</span>
                    </li>
                @endforeach
                @if ($hiddenBlocks)
                    <li wire:key="hidden-blocks"><span>Blocks {{ $hiddenBlocks === 1 ? 'a card you can’t see' : "{$hiddenBlocks} cards you can’t see" }}</span></li>
                @endif
            </ul>
        @elseif (! $canUpdate)
            <p class="card-quiet">None</p>
        @endif
        @if ($canUpdate)
            <button type="button" id="card-add-blocker" class="board-text-btn" wire:click="mountAction('addBlocker')"><x-board-icon name="plus" /> Add blocker</button>
        @endif
    </section>

    <section>
        <h2 class="card-label">Links</h2>
        @if ($links->isNotEmpty())
            <ul class="card-links">
                @foreach ($links as $link)
                    <li wire:key="link-{{ $link->id }}">
                        <x-board-icon name="link" />
                        <a href="{{ $link->url }}" title="{{ $link->url }}">{{ $link->title ?? $link->url }}</a>
                        @if ($canUpdate)
                            <button type="button" class="board-icon-btn" wire:click="mountAction('editLink', { link: {{ $link->id }} })" aria-label="Edit link {{ $link->title ?? $link->url }}"><x-board-icon name="edit" /></button>
                            <button type="button" class="board-icon-btn" wire:click="removeLink({{ $link->id }})" aria-label="Remove link {{ $link->title ?? $link->url }}"><x-board-icon name="close" /></button>
                        @endif
                    </li>
                @endforeach
            </ul>
        @elseif (! $canUpdate)
            <p class="card-quiet">None</p>
        @endif
        @if ($canUpdate)
            <button type="button" id="card-add-link" class="board-text-btn" wire:click="mountAction('addLink')"><x-board-icon name="plus" /> Add link</button>
        @endif
    </section>

    <section>
        <h2 id="card-watchers" class="card-label" tabindex="-1">Watchers</h2>
        <div class="card-labels">
            @foreach ($watchers as $watcher)
                <span class="board-label" data-color="{{ $watcher->color->value }}" wire:key="watcher-{{ $watcher->id }}">
                    {{ $watcher->name }}
                    @if ($canComment)
                        <button type="button" wire:click="removeWatcher({{ $watcher->id }})" aria-label="Remove watcher {{ $watcher->name }}"><x-board-icon name="close" /></button>
                    @endif
                </span>
            @endforeach
            @if ($canAddWatcher)
                <button type="button" id="card-add-watcher" class="board-text-btn" wire:click="mountAction('addWatcher')"><x-board-icon name="plus" /> Add<span class="fi-sr-only"> watcher</span></button>
            @elseif ($watchers->isEmpty())
                <p class="card-quiet">None</p>
            @endif
        </div>
    </section>
</aside>
