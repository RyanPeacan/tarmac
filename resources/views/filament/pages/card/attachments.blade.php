@if ($attachments->isNotEmpty() || $canUpdate)
    <section class="card-attachments" aria-labelledby="card-attachments-heading" x-bind:class="isDragging && 'is-target'">
        <div class="card-label-row">
            <h2 id="card-attachments-heading" class="card-heading" tabindex="-1">Attachments @if ($attachments->isNotEmpty()) <span class="card-mono">{{ $attachments->count() }}</span> @endif</h2>
            @if ($canUpdate)
                <input type="file" multiple hidden x-ref="picker" data-url="{{ route('filament.app.attachments.store', ['cardKey' => $card->key]) }}" data-max-mb="{{ config('tarmac.attachment_max_mb') }}" x-on:change="attach($el.files); $el.value = ''">
                <button type="button" id="card-attach" class="board-btn" x-on:click="$refs.picker.click()"><x-board-icon name="attach" /> Attach file</button>
            @endif
        </div>

        @if ($attachments->isEmpty())
            <p class="card-quiet">Choose files, drop them here or paste a screenshot.</p>
        @else
            <ul class="card-files">
                @foreach ($attachments as $attachment)
                    @php($url = route('filament.app.attachments.show', $attachment))
                    <li wire:key="attachment-{{ $attachment->id }}">
                        <a class="card-file-preview" href="{{ $url }}" tabindex="-1" aria-hidden="true" draggable="false" @if ($attachment->type->isImage()) target="_blank" @else download @endif>
                            @if ($attachment->type->isImage())
                                <img src="{{ $url }}" alt="" loading="lazy" draggable="false">
                            @else
                                <x-board-icon name="file" />
                            @endif
                        </a>
                        <div class="card-file-about">
                            <div>
                                <p class="card-file-name" title="{{ $attachment->name }}">{{ $attachment->name }}</p>
                                <p class="card-file-detail">{{ $attachment->type->label() }} · {{ Number::fileSize($attachment->size) }} · {{ $attachment->uploader->name }}</p>
                            </div>
                            @if ($attachment->type->isImage())
                                <a class="board-text-btn" href="{{ $url }}" target="_blank">Open<span class="fi-sr-only"> {{ $attachment->name }} in a new tab</span></a>
                            @else
                                <a class="board-text-btn" href="{{ $url }}" download>Download<span class="fi-sr-only"> {{ $attachment->name }}</span></a>
                            @endif
                            @if ($canUpdate)
                                <button type="button" class="board-icon-btn" wire:click="mountAction('deleteAttachment', { attachment: {{ $attachment->id }} })" aria-label="Delete {{ $attachment->name }}"><x-board-icon name="trash" /></button>
                            @endif
                        </div>
                    </li>
                @endforeach
            </ul>
        @endif

        <div wire:ignore>
            <ul class="card-uploads">
                <template x-for="upload in uploads" x-bind:key="upload.id">
                    <li x-bind:class="upload.problem && 'is-problem'">
                        <p><strong x-text="upload.name"></strong> <span x-text="upload.problem ?? `${upload.percent}%`"></span></p>
                        <div class="card-progress" aria-hidden="true" x-show="!upload.problem"><div x-bind:style="{ width: `${upload.percent}%` }"></div></div>
                        <button type="button" class="board-icon-btn" x-show="upload.problem" data-dismiss x-on:click="dismissProblem(upload)" x-bind:aria-label="`Dismiss ${upload.name}`"><x-board-icon name="close" /></button>
                    </li>
                </template>
            </ul>
            <p class="fi-sr-only" role="status" x-text="uploadNews"></p>
        </div>
    </section>
@endif
