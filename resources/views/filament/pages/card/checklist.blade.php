@php
    $done = $items->where('is_done', true)->count();
    $isEditedItemGone = $editedItemId !== null && ! $items->contains('id', $editedItemId);
@endphp

@if ($items->isNotEmpty() || $canUpdate || $isEditedItemGone || $newItem !== '')
    <section class="card-checklist" aria-labelledby="card-checklist-heading">
        <div class="card-label-row">
            <h2 id="card-checklist-heading" class="card-heading">Checklist</h2>
            @if ($items->isNotEmpty())
                <span class="card-mono">{{ $done }} of {{ $items->count() }} done</span>
            @endif
        </div>

        @if ($items->isNotEmpty())
            <div @class(['card-progress', 'is-complete' => $done === $items->count()]) aria-hidden="true"><div style="width: {{ $done / $items->count() * 100 }}%"></div></div>
        @endif

        <ul @if ($items->isEmpty() && ! $isEditedItemGone) hidden @endif>
            @foreach ($items as $item)
                <li wire:key="item-{{ $item->id }}">
                    @if ($editedItemId === $item->id)
                        @include('filament.pages.card.item-form')
                    @else
                        <button type="button" role="checkbox" @class(['card-check', 'is-done' => $item->is_done]) aria-checked="{{ $item->is_done ? 'true' : 'false' }}" wire:click="toggleItem({{ $item->id }}, {{ $item->is_done ? 'false' : 'true' }})" @disabled(! $canUpdate)>
                            <span class="card-check-box"><svg viewBox="0 0 12 12" fill="none" aria-hidden="true"><path d="M2.5 6.2l2.3 2.3 4.7-4.9" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg></span>
                            <span class="card-check-text">{{ $item->text }}</span>
                        </button>
                        @if ($canUpdate)
                            <button type="button" id="card-edit-item-{{ $item->id }}" class="board-icon-btn" wire:click="startEditingItem({{ $item->id }})" aria-label="Edit “{{ $item->text }}”"><x-board-icon name="edit" /></button>
                            <button type="button" class="board-icon-btn" wire:click="removeItem({{ $item->id }})" aria-label="Remove “{{ $item->text }}”"><x-board-icon name="close" /></button>
                        @endif
                    @endif
                </li>
            @endforeach
            @if ($isEditedItemGone)
                <li wire:key="item-{{ $editedItemId }}">@include('filament.pages.card.item-form')</li>
            @endif
        </ul>

        @if ($canUpdate || $newItem !== '')
            <form class="card-inline-form" wire:submit="addItem">
                <input id="card-new-item" type="text" class="card-input" wire:model="newItem" data-saved="" maxlength="1000" aria-label="New checklist item" placeholder="Add a checklist item…" autocomplete="off" @readonly(! $canUpdate)>
                <button type="submit" class="board-btn" @disabled(! $canUpdate)>Add</button>
            </form>
            @error('newItem') <p class="card-error" role="alert">{{ $message }}</p> @enderror
        @endif
    </section>
@endif
