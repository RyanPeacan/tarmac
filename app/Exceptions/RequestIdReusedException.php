<?php

declare(strict_types=1);

namespace App\Exceptions;

use DomainException;

class RequestIdReusedException extends DomainException
{
    public function __construct()
    {
        parent::__construct('This request_id was already used with other arguments. Nothing was changed. Use a new request_id for a new request.');
    }
}
