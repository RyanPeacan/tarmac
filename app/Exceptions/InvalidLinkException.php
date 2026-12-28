<?php

declare(strict_types=1);

namespace App\Exceptions;

use DomainException;

class InvalidLinkException extends DomainException
{
    public function __construct()
    {
        parent::__construct('Give the full address of a page, starting with https:// or http://, without a username or password in it.');
    }
}
