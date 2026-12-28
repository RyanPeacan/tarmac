<?php

declare(strict_types=1);

namespace Tests\Concurrency;

use App\Actions\Users\SetProjectLimits;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;

class LimitUsers
{
    /**
     * Keeps setting and lifting someone's project limits.
     *
     * @return Closure(): int
     */
    public static function job(int $rounds, float $startAt, int $actorId, int $userId): Closure
    {
        $connection = DB::getDefaultConnection();
        $database = DB::getDatabaseName();

        return static function () use ($rounds, $startAt, $actorId, $userId, $connection, $database): int {
            config(["database.connections.{$connection}.database" => $database]);
            DB::purge();
            $actor = User::findOrFail($actorId);
            $user = User::findOrFail($userId);
            time_sleep_until($startAt);

            for ($round = 0; $round < $rounds; $round++) {
                app(SetProjectLimits::class)->handle($actor, $user, $round % 2 === 0 ? [] : null);
            }

            return $rounds;
        };
    }
}
