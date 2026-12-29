<?php

declare(strict_types=1);

namespace App\Filament\AvatarProviders;

use Filament\AvatarProviders\Contracts\AvatarProvider;
use Filament\Facades\Filament;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class InitialsAvatarProvider implements AvatarProvider
{
    public function get(Model|Authenticatable $record): string
    {
        $name = (string) preg_replace('/[^\p{L}\p{N}\s]+/u', '', Filament::getNameForDefaultAvatar($record));
        $initials = Str::substr(Str::initials($name, capitalize: true), 0, 2);

        return 'data:image/svg+xml;base64,'.base64_encode(<<<SVG
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64">
                <rect width="64" height="64" fill="#0f172a"/>
                <text x="32" y="33" fill="#f1f5f9" font-family="sans-serif" font-weight="600" font-size="25" text-anchor="middle" dominant-baseline="central">{$initials}</text>
            </svg>
            SVG);
    }
}
