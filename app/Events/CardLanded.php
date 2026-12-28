<?php

declare(strict_types=1);

namespace App\Events;

use App\Enums\LandingReason;
use App\Models\Agent;
use App\Models\BoardList;
use App\Models\Card;
use App\Models\User;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A card arrived in a list, or is no longer blocked there. Moving it within its list doesn't count.
 */
class CardLanded implements ShouldDispatchAfterCommit
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly Card $card,
        public readonly BoardList $list,
        public readonly LandingReason $reason,
        public readonly User|Agent $actor,
    ) {}
}
