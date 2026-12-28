<?php

declare(strict_types=1);

namespace App\Actions\Cards;

use App\Actions\Activity\RecordActivity;
use App\Actions\Board\BoardTransaction;
use App\Enums\ActivityEvent;
use App\Jobs\DeleteStoredFiles;
use App\Models\Agent;
use App\Models\Attachment;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

class DeleteAttachment
{
    public function __construct(
        private BoardTransaction $board,
        private RecordActivity $recordActivity,
    ) {}

    public function handle(User|Agent $actor, Attachment $attachment): void
    {
        $this->board->run(function () use ($actor, $attachment): void {
            $attachment = Attachment::query()->findOrFail($attachment->id);
            Gate::forUser($actor)->authorize('update', $attachment->card);

            $attachment->delete();
            DeleteStoredFiles::dispatch([$attachment->path]);

            $this->recordActivity->handle(ActivityEvent::AttachmentDeleted, $attachment->card, $actor, ['attachment_id' => $attachment->id]);
        });
    }
}
