<?php

declare(strict_types=1);

namespace App\Exceptions;

use DomainException;

class LabelExistsException extends DomainException
{
    public function __construct()
    {
        parent::__construct('A label with this name already exists.');
    }
}
