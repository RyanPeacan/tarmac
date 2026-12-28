<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;
use Illuminate\Support\Carbon;

enum AdminTokenLifetime: int implements HasLabel
{
    case Day = 1;
    case Week = 7;
    case Month = 30;

    public function getLabel(): string
    {
        return $this === self::Day ? '1 day' : "{$this->value} days";
    }

    public function expiresAt(): Carbon
    {
        return now()->addDays($this->value);
    }
}
