<?php

declare(strict_types=1);

namespace App\Exceptions;

use DomainException;

class InvalidRepoException extends DomainException
{
    public function __construct()
    {
        parent::__construct('Give the address of the repo, such as github.com/example/app.');
    }
}
