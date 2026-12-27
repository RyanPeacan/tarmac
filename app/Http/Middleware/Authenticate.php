<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use Filament\Facades\Filament;
use Filament\Http\Middleware\Authenticate as FilamentAuthenticate;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\Request;

class Authenticate extends FilamentAuthenticate
{
    private const string SESSION_KEY = 'session_version';

    /**
     * @param  Request  $request
     * @param  array<string>  $guards
     */
    protected function authenticate($request, array $guards): void
    {
        /** @var SessionGuard $guard */
        $guard = Filament::auth();
        $user = $guard->user();

        if ($user instanceof User && $this->isRevoked($request, $user)) {
            $guard->logoutCurrentDevice();
            $request->session()->invalidate();
        }

        parent::authenticate($request, $guards);
    }

    private function isRevoked(Request $request, User $user): bool
    {
        $version = $request->session()->remember(self::SESSION_KEY, fn (): int => $user->session_version);

        return ! $user->isActive() || $version !== $user->session_version;
    }
}
