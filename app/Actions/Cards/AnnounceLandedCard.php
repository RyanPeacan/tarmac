<?php

declare(strict_types=1);

namespace App\Actions\Cards;

use App\Enums\LandingReason;
use App\Events\CardLanded;
use App\Models\Agent;
use App\Models\BoardList;
use App\Models\Card;
use App\Models\User;

class AnnounceLandedCard
{
    public function __construct(private SendLandedCard $sendLandedCard) {}

    /**
     * Call it inside a BoardTransaction, after every change is saved, so a delivery
     * is recorded exactly when the change is.
     */
    public function handle(Card $card, BoardList $list, LandingReason $reason, User|Agent $actor): void
    {
        CardLanded::dispatch($card, $list, $reason, $actor);

        // A blocked card lands again once its last blocker is finished.
        $isAnnounced = $list->sends_landing_webhooks && ! $card->isBlocked();
        $card->forceFill(['announced_at' => $isAnnounced ? now() : null])->save();

        if ($isAnnounced) {
            $this->sendLandedCard->handle($card, $list, $reason, $actor);
        }
    }
}
