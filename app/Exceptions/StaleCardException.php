<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Models\Card;
use DomainException;

class StaleCardException extends DomainException
{
    public function __construct(public readonly Card $current)
    {
        parent::__construct("{$current->key} has changed since you read it. Look at the current text and try again.");
    }
}
