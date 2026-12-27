<?php

declare(strict_types=1);

namespace App\Exceptions;

use DomainException;

class LastAdminException extends DomainException
{
    public function __construct()
    {
        parent::__construct('This is the last active admin. Make someone else an admin first.');
    }
}
