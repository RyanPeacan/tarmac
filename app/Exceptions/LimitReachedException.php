<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Models\Card;
use App\Models\Label;
use DomainException;

class LimitReachedException extends DomainException
{
    public static function labels(): self
    {
        return new self('There are already '.Label::MOST.' labels. Use one of those, or ask someone to delete some first.');
    }

    /**
     * @param  string  $parts  What the card has too many of, such as "links".
     */
    public static function card(string $parts): self
    {
        return new self('A card can have '.Card::MOST_PARTS." {$parts} at most. Remove some first.");
    }

    public static function blocks(Card $blocker): self
    {
        return new self("{$blocker->key} already blocks ".Card::MOST_PARTS.' cards, which is the most a card can block.');
    }
}
