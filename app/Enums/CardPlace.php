<?php

declare(strict_types=1);

namespace App\Enums;

enum CardPlace: string
{
    case Top = 'top';
    case Bottom = 'bottom';
    case Before = 'before';
    case After = 'after';
}
