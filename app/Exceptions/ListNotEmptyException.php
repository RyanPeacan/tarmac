<?php

declare(strict_types=1);

namespace App\Exceptions;

use DomainException;

class ListNotEmptyException extends DomainException
{
    public function __construct()
    {
        parent::__construct('This list still has cards, counting archived and deleted ones. Choose another list for them.');
    }
}
