@php
    $tabs = ['all' => 'All', 'comments' => 'Comments', 'activity' => 'Activity'];
@endphp

<section class="card-timeline" aria-labelledby="card-timeline-heading">
    <header>
        <h2 id="card-timeline-heading" class="card-heading">Comments &amp; activity</h2>
        <div class="card-tabs" role="group" aria-label="Show">
            @foreach ($tabs as $kind => $label)
                <button type="button" wire:key="tab-{{ $kind }}" wire:click="showTimeline('{{ $kind }}')" aria-pressed="{{ $timeline === $kind ? 'true' : 'false' }}">{{ $label }} <span>{{ $counts[$kind] }}</span></button>
            @endforeach
        </div>
    </header>

    <div class="card-timeline-body">
        @if ($counts[$timeline] > $shown)
            <button type="button" class="board-more" wire:click="showOlder">Show older</button>
        @endif

        @if ($entries->isEmpty())
            <p class="card-quiet">{{ $timeline === 'activity' ? 'No activity yet.' : 'No comments yet.' }}</p>
        @else
            <ol>
                @foreach ($entries as $entry)
                    @if ($entry instanceof \App\Models\Comment)
                        @php($isAgent = $entry->author_type === 'agent')
                        <li @class(['card-comment', 'is-agent' => $isAgent]) wire:key="comment-{{ $entry->id }}" @if ($isAgent) data-color="{{ $entry->author?->color->value }}" @endif>
                            <div class="card-comment-head">
                                <span @class(['card-avatar', 'is-agent' => $isAgent]) aria-hidden="true">{{ Str::upper(Str::substr($entry->author?->name ?? '?', 0, 1)) }}</span>
                                <strong>{{ $entry->author?->name ?? 'Someone' }}</strong>
                                @if ($isAgent)
                                    <span class="card-badge is-agent">Agent</span>
                                @endif
                                <span class="card-mono">
                                    <time datetime="{{ $entry->created_at->toIso8601String() }}">{{ $entry->created_at->diffForHumans(short: true) }}</time>{{ $entry->updated_at->isAfter($entry->created_at) ? ' · edited' : '' }}{{ $entry->via === null ? '' : " · via {$entry->via}" }}
                                </span>
                            </div>
                            @if ($editedCommentId === $entry->id)
                                <form class="card-form" wire:submit="saveComment">
                                    <textarea id="card-comment-text" class="card-input" rows="4" wire:model="commentText" data-saved="{{ $entry->body }}" required aria-label="Your comment"></textarea>
                                    @error('commentText') <p class="card-error" role="alert">{{ $message }}</p> @enderror
                                    <div class="card-form-actions">
                                        <button type="button" class="board-btn" wire:click="stopEditingComment">Cancel</button>
                                        <button type="submit" class="board-btn is-primary">Save comment</button>
                                    </div>
                                </form>
                            @else
                                <div class="card-prose">{{ $markdown->toHtml($entry->body) }}</div>
                                @if ($canComment && $entry->isBy($actor))
                                    <div class="card-comment-actions">
                                        <button type="button" id="card-edit-comment-{{ $entry->id }}" class="board-text-btn" wire:click="startEditingComment({{ $entry->id }})">Edit<span class="fi-sr-only"> your comment</span></button>
                                        <button type="button" class="board-text-btn" wire:click="mountAction('deleteComment', { comment: {{ $entry->id }} })">Delete<span class="fi-sr-only"> your comment</span></button>
                                    </div>
                                @endif
                            @endif
                        </li>
                    @else
                        @php($detail = $hiddenKeys->contains($entry->properties['blocker'] ?? null) ? 'a card you can’t see' : $entry->detail())
                        <li class="card-event" wire:key="activity-{{ $entry->id }}">
                            <x-board-icon name="activity" />
                            <span><strong>{{ $entry->actor_name ?? 'Server' }}</strong> {{ Str::lcfirst($entry->event->getLabel()) }}{{ $detail === null ? '' : " · {$detail}" }}</span>
                            <time class="card-mono" datetime="{{ $entry->created_at->toIso8601String() }}">{{ $entry->created_at->diffForHumans(short: true) }}{{ $entry->via === null ? '' : " · via {$entry->via}" }}</time>
                        </li>
                    @endif
                @endforeach
            </ol>
        @endif

        <form class="card-form card-composer" wire:submit="addComment">
            <label for="card-new-comment">Add a comment</label>
            <textarea id="card-new-comment" class="card-input" rows="3" wire:model="newComment" data-saved="" @readonly(! $canComment) placeholder="{{ $canComment ? 'Write a note for people or agents…' : 'Restore this card to comment on it.' }}" @error('newComment') aria-invalid="true" aria-describedby="card-comment-error" @enderror></textarea>
            @error('newComment') <p id="card-comment-error" class="card-error" role="alert">{{ $message }}</p> @enderror
            <div class="card-form-actions">
                <small>You can use Markdown.</small>
                <button type="submit" class="board-btn is-primary" @disabled(! $canComment)>Post comment</button>
            </div>
        </form>
    </div>
</section>
