<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\Concurrency;
use Illuminate\Support\Facades\DB;
use Tests\Concurrency\LimitUsers;

it('lets two admins change each other at the same moment', function () {
    [$first, $second] = User::factory()->admin()->count(2)->create()->modelKeys();
    $startAt = microtime(true) + 2;

    expect(Concurrency::driver('process')->run([
        LimitUsers::job(100, $startAt, $first, $second),
        LimitUsers::job(100, $startAt, $second, $first),
    ]))->toBe([100, 100]);
})->skip(fn (): bool => DB::getDatabaseName() === ':memory:', 'SQLite in memory belongs to one process.');
