<?php

declare(strict_types=1);

use App\Models\BoardList;
use App\Models\Card;
use App\Models\User;
use App\Models\Webhook;
use Illuminate\Support\Facades\Concurrency;
use Illuminate\Support\Facades\DB;
use Tests\Concurrency\EditWebhooks;
use Tests\Concurrency\MoveRandomCards;

it('changes webhooks while cards land', function () {
    $userId = User::factory()->admin()->create()->id;
    $lists = BoardList::factory()->count(3)->create(['sends_landing_webhooks' => true]);
    $cardIds = Card::factory()->count(10)->for($lists[0], 'list')->create()->modelKeys();
    // Reserved for documentation, so the other processes refuse to connect to it.
    $webhookId = Webhook::factory()->create(['address' => 'https://192.0.2.1/hook'])->id;
    $startAt = microtime(true) + 2;

    [$moves, $sameMoves, $rounds] = Concurrency::driver('process')->run([
        MoveRandomCards::job(1, 60, $startAt, $userId, $lists->modelKeys(), $cardIds),
        MoveRandomCards::job(2, 60, $startAt, $userId, $lists->modelKeys(), $cardIds),
        EditWebhooks::job(40, $startAt, $userId, $webhookId, $lists->modelKeys()),
    ]);

    expect([$moves['moved'], $sameMoves['moved'], $rounds])->toBe([60, 60, 40])
        ->and(Webhook::count())->toBe(1);
})->skip(fn (): bool => DB::getDatabaseName() === ':memory:', 'SQLite in memory belongs to one process.');
