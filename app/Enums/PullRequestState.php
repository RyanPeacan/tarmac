<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * In the order that decides which one the board shows for a card with several pull requests.
 */
enum PullRequestState: string implements HasLabel
{
    case Open = 'open';
    case Merged = 'merged';
    case Closed = 'closed';

    public function getLabel(): string
    {
        return match ($this) {
            self::Open => 'Open',
            self::Merged => 'Merged',
            self::Closed => 'Closed',
        };
    }
}
