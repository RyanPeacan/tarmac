<form class="card-item-form" wire:submit="saveItem" x-on:keydown.escape.stop="$wire.stopEditingItem()">
    <div class="card-inline-form">
        <input id="card-item-text" type="text" class="card-input" wire:model="itemText" data-saved="{{ $itemTextBefore }}" maxlength="1000" required aria-label="Text of the item" autocomplete="off">
        <button type="submit" class="board-btn is-primary">Save</button>
        <button type="button" class="board-btn" wire:click="stopEditingItem">Cancel</button>
    </div>
    @error('itemText') <p class="card-error" role="alert">{{ $message }}</p> @enderror
    @if ($isEditedItemGone)
        <p class="card-error" role="alert">Someone removed this item. Save to add it again.</p>
    @elseif ($isItemChanged)
        <p class="card-error" role="alert">Someone changed this to “{{ $itemTextBefore }}”. Save again to keep yours.</p>
    @endif
</form>
