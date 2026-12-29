<ul class="card-links">
    @foreach ($links as $link)
        @php($state = $link->pullRequestState())
        <li wire:key="link-{{ $link->id }}">
            @if ($state)
                <x-board-icon :name="'pull-request-'.$state->value" :data-pull-request="$state->value" />
            @else
                <x-board-icon name="link" />
            @endif
            <a href="{{ $link->url }}" title="{{ $link->url }}" target="_blank" rel="noopener noreferrer">
                @if ($state)<span class="fi-sr-only">{{ $state->getLabel() }} pull request: </span>@endif{{ $link->label() }}<span class="fi-sr-only"> (opens in a new tab)</span>
            </a>
            @if ($canUpdate)
                <button type="button" class="board-icon-btn" wire:click="mountAction('editLink', { link: {{ $link->id }} })" aria-label="Edit link {{ $link->label() }}"><x-board-icon name="edit" /></button>
                <button type="button" class="board-icon-btn" wire:click="removeLink({{ $link->id }})" aria-label="Remove link {{ $link->label() }}"><x-board-icon name="close" /></button>
            @endif
        </li>
    @endforeach
</ul>
