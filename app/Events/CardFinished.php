<?php

declare(strict_types=1);

namespace App\Events;

use App\Models\Agent;
use App\Models\Card;
use App\Models\User;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Other cards no longer have to wait for this one: it reached a finished list, or left the board.
 */
class CardFinished implements ShouldDispatchAfterCommit
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly Card $card,
        public readonly User|Agent $actor,
    ) {}
}
