<?php

declare(strict_types=1);

namespace App\Filament\Concerns;

use App\Models\AdminToken;
use App\Models\McpClient;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Support\Str;

trait ShowsTokenUse
{
    private const int WARN_DAYS_BEFORE_EXPIRY = 14;

    private const int ADMIN_WARN_DAYS_BEFORE_EXPIRY = 2;

    private static function lastUsedColumn(): TextColumn
    {
        return TextColumn::make('last_used')
            ->state(fn (McpClient|AdminToken $record): string => Str::ucfirst($record->token?->last_used_at?->diffForHumans() ?? 'Never'))
            ->description(fn (McpClient|AdminToken $record): ?string => $record->token?->last_used_ip)
            ->wrap()
            ->extraAttributes(['class' => 'has-mono-description']);
    }

    private static function expiryColumn(): TextColumn
    {
        return TextColumn::make('expiry')
            ->state(self::expiry(...))
            ->badge(fn (McpClient|AdminToken $record): bool => self::expiryColor($record) !== null)
            ->color(self::expiryColor(...));
    }

    private static function lastUse(McpClient|AdminToken $record): string
    {
        $token = $record->token;

        return $token?->last_used_at === null
            ? 'It was never used.'
            : "It was last used {$token->last_used_at->diffForHumans()} from {$token->last_used_ip}.";
    }

    private static function expiry(McpClient|AdminToken $record): string
    {
        $expiresAt = $record->token?->expires_at;

        return match (true) {
            $expiresAt === null => 'Expired',
            $expiresAt->isPast() => 'Expired '.$expiresAt->diffForHumans(),
            default => (self::expiryColor($record) === null ? 'In ' : 'Expires in ')
                .Str::plural('day', (int) ceil(now()->diffInDays($expiresAt)), prependCount: true),
        };
    }

    private static function expiryColor(McpClient|AdminToken $record): ?string
    {
        $expiresAt = $record->token?->expires_at;
        $warnDays = $record instanceof AdminToken ? self::ADMIN_WARN_DAYS_BEFORE_EXPIRY : self::WARN_DAYS_BEFORE_EXPIRY;

        return match (true) {
            $expiresAt === null, $expiresAt->isPast() => 'danger',
            $expiresAt->isBefore(now()->addDays($warnDays)) => 'warning',
            default => null,
        };
    }
}
