<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Models\ConnectedApp;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Passport\Guards\TokenGuard;

/**
 * Finds the chat app that an access token from Passport belongs to.
 */
class FindConnectedApp
{
    public function __invoke(Request $request): ?ConnectedApp
    {
        // Passport's tokens have three parts. It reports an error for anything else.
        if (substr_count((string) $request->bearerToken(), '.') !== 2) {
            return null;
        }

        /** @var TokenGuard $passport */
        $passport = Auth::guard('passport');
        $user = $passport->user();

        if (! $user instanceof User || ! $user->isActive()) {
            return null;
        }

        $app = $user->connectedApps()->active()->firstWhere('client_id', $passport->client()?->id);
        $app?->forceFill(['last_used_at' => now()])->save();

        return $app?->setRelation('user', $user);
    }
}
