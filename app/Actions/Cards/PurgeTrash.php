<?php

declare(strict_types=1);

namespace App\Actions\Cards;

use App\Actions\Activity\RecordActivity;
use App\Actions\Board\BoardTransaction;
use App\Enums\ActivityEvent;
use App\Jobs\DeleteStoredFiles;
use App\Models\Attachment;
use App\Models\Card;
use Illuminate\Support\Collection;

class PurgeTrash
{
    public const int DAYS_KEPT = 30;

    /** S3 takes them one request at a time, and a job has a minute. */
    private const int FILES_PER_JOB = 100;

    public function __construct(
        private BoardTransaction $board,
        private RecordActivity $recordActivity,
    ) {}

    public function handle(): int
    {
        return $this->board->run(function (): int {
            $cards = Card::onlyTrashed()
                ->select(['id', 'deleted_at'])
                ->where('deleted_at', '<=', now()->subDays(self::DAYS_KEPT))
                ->get();

            Attachment::query()->whereIn('card_id', $cards->modelKeys())->pluck('path')
                ->chunk(self::FILES_PER_JOB)
                ->each(fn (Collection $paths) => DeleteStoredFiles::dispatch($paths->all()));

            foreach ($cards as $card) {
                $this->recordActivity->handle(ActivityEvent::CardDeletedForGood, $card, null);
                $card->forceDelete();
            }

            return $cards->count();
        });
    }
}
