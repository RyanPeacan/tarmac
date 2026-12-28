<?php

declare(strict_types=1);

namespace App\Actions\Apps;

use App\Actions\Activity\RecordActivity;
use App\Enums\ActivityEvent;
use App\Models\ConnectedApp;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class ConnectApp
{
    public function __construct(private RecordActivity $recordActivity) {}

    /**
     * Replaces the app's earlier connection to this person, and everything issued for it.
     */
    public function handle(User $user, string $clientId, string $redirectUri, bool $isReadOnly): ConnectedApp
    {
        return DB::transaction(function () use ($user, $clientId, $redirectUri, $isReadOnly): ConnectedApp {
            $signedInVersion = $user->session_version;
            $user = User::query()->lockForUpdate()->findOrFail($user->id);

            // An admin may have ended this session while the request waited for the lock.
            abort_unless($user->isActive() && $user->session_version === $signedInVersion, 403);

            // Also revokes tokens that were issued while the app was being disconnected.
            $user->connectedApps()->firstOrNew(['client_id' => $clientId])->disconnect();

            $app = $user->connectedApps()->create([
                'client_id' => $clientId,
                'redirect_uri' => $redirectUri,
                'is_read_only' => $isReadOnly,
            ]);

            $this->recordActivity->handle(ActivityEvent::AppConnected, $user, $user, [
                'app' => $app->name,
                'access' => $app->accessLabel(),
            ]);

            return $app;
        });
    }
}
