<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Models\Card;
use DomainException;

class ClaimEndedException extends DomainException
{
    public function __construct(Card $card)
    {
        parent::__construct("The claim this request_id made on {$card->key} has ended. Use a new request_id to claim again.");
    }
}
