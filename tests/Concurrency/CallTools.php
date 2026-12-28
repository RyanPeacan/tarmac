<?php

declare(strict_types=1);

namespace Tests\Concurrency;

use Closure;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CallTools
{
    /**
     * Calls a tool on /mcp several times, starting each call at the same moment as the other processes.
     *
     * @param  list<array<string, mixed>>  $calls  The arguments of each call.
     * @return Closure(): list<string|null> The key of the card in each answer.
     */
    public static function job(float $startAt, string $secret, string $tool, array $calls): Closure
    {
        $connection = DB::getDefaultConnection();
        $database = DB::getDatabaseName();

        return static function () use ($startAt, $secret, $tool, $calls, $connection, $database): array {
            config(["database.connections.{$connection}.database" => $database, 'app.debug' => false]);
            DB::purge();
            $keys = [];

            foreach ($calls as $index => $arguments) {
                $moment = $startAt + $index * 0.1;

                if (microtime(true) < $moment) {
                    time_sleep_until($moment);
                }

                app('auth')->forgetGuards();
                $answer = app(Kernel::class)->handle(Request::create('/mcp', 'POST', server: [
                    'CONTENT_TYPE' => 'application/json',
                    'HTTP_ACCEPT' => 'application/json, text/event-stream',
                    'HTTP_AUTHORIZATION' => "Bearer {$secret}",
                ], content: (string) json_encode([
                    'jsonrpc' => '2.0',
                    'id' => 1,
                    'method' => 'tools/call',
                    'params' => ['name' => $tool, 'arguments' => $arguments],
                ])));
                $keys[] = json_decode((string) $answer->getContent(), true)['result']['structuredContent']['card']['key'] ?? null;
            }

            return $keys;
        };
    }
}
