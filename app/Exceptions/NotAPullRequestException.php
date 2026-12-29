<?php

declare(strict_types=1);

namespace App\Exceptions;

use DomainException;

class NotAPullRequestException extends DomainException
{
    public function __construct()
    {
        parent::__construct('That link isn\'t a pull request on GitHub or Bitbucket, so it can\'t be marked as open, merged or closed.');
    }
}
