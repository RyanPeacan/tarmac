<?php

declare(strict_types=1);

namespace App\Exceptions;

use DomainException;

class ListsChangedException extends DomainException
{
    public function __construct()
    {
        parent::__construct('Name every list exactly once. The lists may have changed since you read them.');
    }
}
