<?php

declare(strict_types=1);

namespace App\Exceptions;

use DomainException;

class InvalidWebhookAddressException extends DomainException
{
    /**
     * @param  bool  $canChange  Whether the same address could work later.
     */
    private function __construct(string $message, public readonly bool $canChange = false)
    {
        parent::__construct($message);
    }

    public static function malformed(): self
    {
        return new self('Give a web address that starts with https://, without a user name or password in it.');
    }

    public static function notFound(): self
    {
        return new self('No server was found at this address.', canChange: true);
    }

    public static function private(): self
    {
        return new self('This address is on a private or local network.');
    }
}
