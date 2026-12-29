<div class="project-icon-field" role="group" aria-labelledby="project-icon-label" x-data="projectIcon" wire:key="project-icon-{{ $project->id }}">
    <p id="project-icon-label" class="fi-fo-field-label-content">Icon</p>
    <div class="project-icon-row">
        <span class="project-icon-preview" data-color="{{ $project->color->value }}">
            @if ($project->iconUrl())
                <img src="{{ $project->iconUrl() }}" alt="">
            @endif
        </span>
        <input
            type="file"
            hidden
            accept="image/png,image/jpeg,image/gif,image/webp"
            x-ref="picker"
            data-url="{{ route('filament.app.project-icons.store', $project) }}"
            data-max-bytes="{{ \App\Models\Project::ICON_MOST_BYTES }}"
            data-limits="{{ $limits }}"
            x-on:change="$el.files[0] && upload($el.files[0]); $el.value = ''"
        >
        <button type="button" class="board-btn" x-ref="choose" x-bind:aria-disabled="isBusy" x-on:click="isBusy || $refs.picker.click()">
            {{ $project->iconUrl() ? 'Replace icon' : 'Upload icon' }}
        </button>
        @if ($project->iconUrl())
            <button type="button" class="board-text-btn" x-bind:aria-disabled="isBusy" x-on:click="isBusy || remove({{ $project->id }})">Remove icon</button>
        @endif
    </div>
    <p class="project-icon-help">{{ $limits }} It is saved at once.</p>
    <p class="project-icon-problem" role="alert" x-text="problem" x-show="problem" x-cloak></p>
    <p class="fi-sr-only" role="status" x-text="isBusy ? 'Saving…' : news"></p>
</div>
