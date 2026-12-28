<?php

declare(strict_types=1);

namespace App\Actions\Cards;

use App\Actions\Activity\RecordActivity;
use App\Actions\Board\BoardTransaction;
use App\Attachments\FileStore;
use App\Enums\ActivityEvent;
use App\Exceptions\FileAddressGoneException;
use App\Exceptions\InvalidFileException;
use App\Models\Agent;
use App\Models\Attachment;
use App\Models\Card;
use App\Models\FileAddress;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Throwable;

class AddAttachment
{
    public function __construct(
        private BoardTransaction $board,
        private RecordActivity $recordActivity,
        private FileStore $files,
    ) {}

    /**
     * @param  resource  $content
     * @param  FileAddress|null  $address  The one-time address it was sent to, which this uses up.
     *
     * @throws InvalidFileException
     * @throws FileAddressGoneException
     */
    public function handle(User|Agent $actor, Card $card, string $name, $content, ?FileAddress $address = null): Attachment
    {
        Gate::forUser($actor)->authorize('update', $card);

        // Storing it can take a while, and nobody else can change the board during the transaction.
        $file = $this->files->keep($content);

        try {
            return $this->board->run(function () use ($actor, $card, $name, $file, $address): Attachment {
                if ($address !== null) {
                    $actor = $address->actor() ?? throw new FileAddressGoneException;
                }

                $card = Card::withTrashed()->findOrFail($card->id);
                Gate::forUser($actor)->authorize('update', $card);

                if ($card->attachments()->count() >= Card::MOST_PARTS) {
                    throw InvalidFileException::cardIsFull();
                }

                if (Attachment::query()->sum('size') + $file['size'] > config()->integer('tarmac.attachment_total_mb') * 1024 * 1024) {
                    throw InvalidFileException::noRoom();
                }

                if ($address?->markUsed() === false) {
                    throw new FileAddressGoneException;
                }

                $attachment = new Attachment(['name' => $name, ...$file]);
                $attachment->card()->associate($card);
                $attachment->uploader()->associate($actor);
                $attachment->via = $actor->via();
                $attachment->save();

                $this->recordActivity->handle(ActivityEvent::AttachmentAdded, $card, $actor, ['attachment_id' => $attachment->id]);

                return $attachment;
            });
        } catch (Throwable $exception) {
            rescue(fn () => $this->files->delete([$file['path']]));

            throw $exception;
        }
    }
}
