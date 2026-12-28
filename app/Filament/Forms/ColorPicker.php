<?php

declare(strict_types=1);

namespace App\Filament\Forms;

use App\Enums\Color;
use Filament\Forms\Components\ToggleButtons;

class ColorPicker
{
    public static function make(): ToggleButtons
    {
        return ToggleButtons::make('color')
            ->options(Color::class)
            ->default(Color::Blue)
            ->required()
            ->inline()
            ->hiddenButtonLabels()
            ->extraAttributes(['class' => 'is-color-picker']);
    }
}
