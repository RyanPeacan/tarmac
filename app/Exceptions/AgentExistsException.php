<?php

declare(strict_types=1);

namespace App\Exceptions;

use DomainException;

class AgentExistsException extends DomainException
{
    public function __construct()
    {
        parent::__construct('An agent with this name already exists.');
    }
}
