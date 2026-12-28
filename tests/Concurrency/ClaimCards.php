<?php

declare(strict_types=1);

namespace Tests\Concurrency;

use App\Access\ProjectAccess;
use App\Actions\Cards\ClaimCard;
use App\Exceptions\CardClaimedException;
use App\Models\Agent;
use App\Models\Card;
use Closure;
use Illuminate\Support\Facades\DB;

class ClaimCards
{
    /**
     * Tries to claim every card, starting each one at the same moment as the other processes.
     *
     * @param  list<int>  $cardIds
     * @return Closure(): list<int> The cards it won.
     */
    public static function job(float $startAt, int $agentId, array $cardIds): Closure
    {
        $connection = DB::getDefaultConnection();
        $database = DB::getDatabaseName();

        return static function () use ($startAt, $agentId, $cardIds, $connection, $database): array {
            config(["database.connections.{$connection}.database" => $database]);
            DB::purge();

            $agent = Agent::findOrFail($agentId)->actingWith(ProjectAccess::everything());
            $won = [];

            foreach ($cardIds as $index => $cardId) {
                $card = Card::findOrFail($cardId);
                $moment = $startAt + $index * 0.05;

                if (microtime(true) < $moment) {
                    time_sleep_until($moment);
                }

                try {
                    app(ClaimCard::class)->handle($agent, $card);
                    $won[] = $cardId;
                } catch (CardClaimedException) {
                }
            }

            return $won;
        };
    }
}
