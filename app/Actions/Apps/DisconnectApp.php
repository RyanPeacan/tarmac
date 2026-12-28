<?php

declare(strict_types=1);

namespace App\Actions\Apps;

use App\Actions\Activity\RecordActivity;
use App\Enums\ActivityEvent;
use App\Models\ConnectedApp;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class DisconnectApp
{
    public function __construct(private RecordActivity $recordActivity) {}

    public function handle(User $actor, ConnectedApp $app): void
    {
        DB::transaction(function () use ($actor, $app): void {
            $app = ConnectedApp::query()->lockForUpdate()->findOrFail($app->id);
            Gate::forUser($actor)->authorize('disconnect', $app);

            $app->disconnect();

            $this->recordActivity->handle(ActivityEvent::AppDisconnected, $actor, $actor, ['app' => $app->name]);
        });
    }
}
