<?php

declare(strict_types=1);

namespace App\Exceptions;

use DomainException;

class RequestResultGoneException extends DomainException
{
    public function __construct()
    {
        parent::__construct('This request_id was already used, and what it made has been deleted since. Use a new request_id to make it again.');
    }
}
