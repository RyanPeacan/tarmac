@php
    $isClaimed = $card->isClaimed();
    [$blockers, $hiddenBlockers] = $card->blockers->partition(fn ($blocker) => $access->allows($blocker->project_id));
    $blockerNames = $blockers->pluck('key');
    $pullRequest = $card->pullRequestState();

    if ($hiddenBlockers->isNotEmpty()) {
        $blockerNames->push($hiddenBlockers->count() === 1 ? 'a card you can’t see' : "{$hiddenBlockers->count()} cards you can’t see");
    }
@endphp

<article
    wire:key="card-{{ $card->id }}"
    wire:sort:item="{{ $card->id }}"
    data-card="{{ $card->id }}"
    data-key="{{ $card->key }}"
    @class(['board-card', 'is-claimed' => $isClaimed, 'is-blocked' => $blockerNames->isNotEmpty(), 'is-paused' => $card->webhooks_paused_at !== null, 'is-finished' => $list->is_finished])
    @if ($isClaimed) data-color="{{ $card->claimant?->color->value }}" @endif
>
    @if ($isClaimed)
        <p class="board-card-agent">
            <span class="board-pulse" aria-hidden="true"></span>
            <span>{{ $card->claimant?->name }}</span>
            <time datetime="{{ $card->claim_active_at->toIso8601String() }}" title="Last active">{{ $card->claim_active_at->diffForHumans(short: true) }}</time>
        </p>
    @endif

    <div class="board-card-top">
        <span class="board-card-key">{{ $card->key }}</span>
        @if ($card->project)
            <span class="board-card-project" data-color="{{ $card->project->color->value }}">
                @if ($card->project->iconUrl())
                    <img src="{{ $card->project->iconUrl() }}" alt="" width="14" height="14" draggable="false">
                @endif
                {{ $card->project->name }}
            </span>
        @endif
        <button type="button" class="board-move-btn" wire:sort:ignore x-on:click="openMenu($el)" aria-haspopup="dialog" aria-label="Move to… {{ $card->key }}">
            <x-board-icon name="move" />
            <span class="board-phone-only">Move to…</span>
        </button>
    </div>

    <h3 class="board-card-title">
        <a href="{{ \App\Filament\Pages\ShowCard::getUrl(['cardKey' => $card->key]) }}" draggable="false" x-on:click="rememberFilters()">{{ $card->title }}</a>
    </h3>

    @if ($blockerNames->isNotEmpty())
        <p class="board-card-blocked">
            <x-board-icon name="blocked" />
            <span>Blocked by <strong>{{ $blockerNames->join(', ', ' and ') }}</strong></span>
        </p>
    @endif

    @if ($card->webhooks_paused_at !== null)
        <p class="board-card-paused">
            <x-board-icon name="bell-off" />
            <span>Webhooks are paused after too many deliveries</span>
        </p>
    @endif

    @if ($card->labels->isNotEmpty() || $card->comments_count || $card->checklist_items_count || $card->attachments_count || $pullRequest)
        <div class="board-card-foot">
            @foreach ($card->labels as $label)
                <span class="board-label" data-color="{{ $label->color->value }}">{{ $label->name }}</span>
            @endforeach
            <span class="board-card-counts">
                @if ($pullRequest)
                    <span title="{{ $pullRequest->getLabel() }} pull request">
                        <x-board-icon :name="'pull-request-'.$pullRequest->value" :data-pull-request="$pullRequest->value" />
                        <span class="fi-sr-only">{{ $pullRequest->getLabel() }} pull request</span>
                    </span>
                @endif
                @if ($card->checklist_items_count)
                    <span @class(['is-complete' => $card->done_items_count === $card->checklist_items_count])>
                        <span class="board-mini-bar" aria-hidden="true"><span style="width: {{ round($card->done_items_count / $card->checklist_items_count * 100) }}%"></span></span>
                        <span class="fi-sr-only">Checklist:</span>
                        {{ $card->done_items_count }}/{{ $card->checklist_items_count }}
                    </span>
                @endif
                @if ($card->comments_count)
                    <span>
                        <x-board-icon name="comment" />
                        {{ $card->comments_count }}
                        <span class="fi-sr-only">{{ Str::plural('comment', $card->comments_count) }}</span>
                    </span>
                @endif
                @if ($card->attachments_count)
                    <span>
                        <x-board-icon name="attach" />
                        {{ $card->attachments_count }}
                        <span class="fi-sr-only">{{ Str::plural('attachment', $card->attachments_count) }}</span>
                    </span>
                @endif
            </span>
        </div>
    @endif
</article>
