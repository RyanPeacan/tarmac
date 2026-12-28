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
    public function handle(User $user, string $clientId, bool $isReadOnly): ConnectedApp
    {
        return DB::transaction(function () use ($user, $clientId, $isReadOnly): ConnectedApp {
            $user = User::query()->lockForUpdate()->findOrFail($user->id);

            $user->connectedApps()->where('client_id', $clientId)->first()?->disconnect();

            $app = $user->connectedApps()->create(['client_id' => $clientId, 'is_read_only' => $isReadOnly]);

            $this->recordActivity->handle(ActivityEvent::AppConnected, $user, $user, [
                'app' => $app->name,
                'access' => $app->accessLabel(),
            ]);

            return $app;
        });
    }
}
