<?php

declare(strict_types=1);

namespace Tests\Concurrency;

use App\Actions\Webhooks\CreateWebhook;
use App\Actions\Webhooks\DeleteWebhook;
use App\Actions\Webhooks\UpdateWebhook;
use App\Models\User;
use App\Models\Webhook;
use Closure;
use Illuminate\Support\Facades\DB;

class EditWebhooks
{
    /**
     * Keeps changing one webhook, and creating and deleting another.
     *
     * @param  list<int>  $listIds
     * @return Closure(): int
     */
    public static function job(int $rounds, float $startAt, int $userId, int $webhookId, array $listIds): Closure
    {
        $connection = DB::getDefaultConnection();
        $database = DB::getDatabaseName();

        return static function () use ($rounds, $startAt, $userId, $webhookId, $listIds, $connection, $database): int {
            config(["database.connections.{$connection}.database" => $database, 'tarmac.allow_private_webhooks' => true]);
            DB::purge();
            $user = User::findOrFail($userId);
            $address = Webhook::findOrFail($webhookId)->address;
            time_sleep_until($startAt);

            for ($round = 0; $round < $rounds; $round++) {
                $lists = $round % 2 === 0 ? $listIds : [];
                app(UpdateWebhook::class)->handle($user, Webhook::findOrFail($webhookId), "Round {$round}", $address, $lists, [], null);
                app(DeleteWebhook::class)->handle($user, app(CreateWebhook::class)->handle($user, 'Short-lived', $address, $listIds, [], null));
            }

            return $rounds;
        };
    }
}
