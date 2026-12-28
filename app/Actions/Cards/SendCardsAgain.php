<?php

declare(strict_types=1);

namespace App\Actions\Cards;

use App\Actions\Board\BoardTransaction;
use App\Enums\LandingReason;
use App\Models\BoardList;

class SendCardsAgain
{
    public function __construct(
        private BoardTransaction $board,
        private SendLandedCard $sendLandedCard,
    ) {}

    /**
     * Sends cards that landed some time ago and still have no agent, as often as their list asks for.
     * Allows 10 seconds, because the scheduler starts a little earlier or later each minute.
     */
    public function handle(): void
    {
        foreach (BoardList::query()->resending()->pluck('id') as $listId) {
            $this->board->run(function () use ($listId): void {
                $list = BoardList::query()->resending()->whereKey($listId)->first();

                if ($list === null) {
                    return;
                }

                $cards = $list->cards()
                    ->onBoard()
                    ->unclaimed()
                    ->unblocked()
                    ->whereNull('webhooks_paused_at')
                    ->where('announced_at', '<=', now()->addSeconds(10)->subMinutes($list->resend_minutes))
                    ->with('project.links')
                    ->ordered()
                    ->get();

                foreach ($cards as $card) {
                    $card->forceFill(['announced_at' => now()])->save();
                    $this->sendLandedCard->handle($card, $list, LandingReason::SentAgain, null);
                }
            });
        }
    }
}
