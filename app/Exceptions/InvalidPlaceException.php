<?php

declare(strict_types=1);

namespace App\Exceptions;

use DomainException;

class InvalidPlaceException extends DomainException
{
    public function __construct()
    {
        parent::__construct('To place a card before or after another, name a different card in the same list.');
    }
}
