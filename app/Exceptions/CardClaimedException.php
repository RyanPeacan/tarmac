<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Models\Card;
use DomainException;

class CardClaimedException extends DomainException
{
    public function __construct(public readonly Card $card)
    {
        parent::__construct("{$card->key} is already claimed by {$card->claimant?->name}.");
    }
}
