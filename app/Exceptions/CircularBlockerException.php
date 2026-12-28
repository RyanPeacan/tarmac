<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Models\Card;
use DomainException;

class CircularBlockerException extends DomainException
{
    /**
     * @param  Card  $inTheWay  The card that already waits for the one being blocked. The actor may not be allowed to see it.
     */
    public function __construct(public readonly Card $inTheWay)
    {
        parent::__construct('These cards would wait for each other in a circle.');
    }
}
