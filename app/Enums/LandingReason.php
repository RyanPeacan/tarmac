<?php

declare(strict_types=1);

namespace App\Enums;

enum LandingReason: string
{
    case Created = 'created';
    case Moved = 'moved';
    case Restored = 'restored';
    case Unblocked = 'unblocked';
    case SentAgain = 'sent_again';
}
