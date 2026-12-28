<?php

declare(strict_types=1);

namespace App\Actions\Apps;

use App\Models\ConnectedApp;
use Laravel\Passport\Client;

class PurgeApps
{
    /** Leaves time to finish approving an app that has just registered. */
    private const int MIN_AGE_HOURS = 24;

    /**
     * Removes connections that ended because nobody used them, and registrations without a connection.
     *
     * @return int How many registrations were removed.
     */
    public function handle(): int
    {
        ConnectedApp::query()
            ->whereNotIn('id', ConnectedApp::query()->active()->select('id'))
            ->get()
            ->each(fn (ConnectedApp $app) => $app->disconnect());

        return Client::query()
            ->where('created_at', '<', now()->subHours(self::MIN_AGE_HOURS))
            ->whereNotIn('id', ConnectedApp::query()->select('client_id'))
            ->delete();
    }
}
