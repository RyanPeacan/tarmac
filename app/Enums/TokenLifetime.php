<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;
use Illuminate\Support\Carbon;

enum TokenLifetime: int implements HasLabel
{
    case Month = 30;
    case Quarter = 90;
    case Year = 365;

    public function getLabel(): string
    {
        return $this === self::Year ? '1 year' : "{$this->value} days";
    }

    public function expiresAt(): Carbon
    {
        return now()->addDays($this->value);
    }
}
