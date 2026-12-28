<?php

declare(strict_types=1);

namespace Tests\Concurrency;

use App\Actions\Cards\MoveCard;
use App\Enums\CardPlace;
use App\Models\BoardList;
use App\Models\Card;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;

class MoveRandomCards
{
    /**
     * A closure made in a Pest file can't be sent to another process, but one made here can.
     *
     * @param  list<int>  $listIds
     * @param  list<int>  $cardIds
     * @return Closure(): array{moved: int, ties: int, began: float, ended: float}
     */
    public static function job(int $seed, int $moves, float $startAt, int $userId, array $listIds, array $cardIds): Closure
    {
        $connection = DB::getDefaultConnection();
        $database = DB::getDatabaseName();

        return static function () use ($seed, $moves, $startAt, $userId, $listIds, $cardIds, $connection, $database): array {
            config(["database.connections.{$connection}.database" => $database]);
            DB::purge();
            mt_srand($seed);

            $user = User::findOrFail($userId);
            $moved = 0;
            $ties = 0;
            time_sleep_until($startAt);
            $began = microtime(true);

            while ($moved < $moves) {
                app(MoveCard::class)->handle(
                    $user,
                    Card::findOrFail($cardIds[array_rand($cardIds)]),
                    BoardList::findOrFail($listIds[array_rand($listIds)]),
                    [CardPlace::Top, CardPlace::Bottom][mt_rand(0, 1)],
                );
                $moved++;
                $ties += self::ties();
            }

            return ['moved' => $moved, 'ties' => $ties, 'began' => $began, 'ended' => microtime(true)];
        };
    }

    public static function ties(): int
    {
        return Card::withTrashed()->toBase()
            ->select('list_id', 'position')
            ->groupBy('list_id', 'position')
            ->havingRaw('count(*) > 1')
            ->get()
            ->count();
    }
}
