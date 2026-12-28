<?php

declare(strict_types=1);

namespace App\Filament\Forms;

use Illuminate\Support\HtmlString;

class TextWithLink extends HtmlString
{
    public function __construct(string $text, string $label, string $url)
    {
        parent::__construct(e($text).' <a href="'.e($url).'" class="fi-link" target="_blank">'.e($label).'</a>');
    }
}
