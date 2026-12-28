<?php

declare(strict_types=1);

use App\Http\Middleware\RedirectToHttps;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(health: '/up')
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->redirectGuestsTo(fn (Request $request): ?string => $request->is('mcp') ? null : route('filament.app.auth.login'));
        $middleware->trustHosts(subdomains: false);
        $middleware->prepend(SecurityHeaders::class);
        $middleware->append(RedirectToHttps::class);
    })
    ->withSchedule(function (Schedule $schedule): void {
        $schedule->command('tarmac:purge-trash')->daily();
        // Laravel removes an expired row only when something asks for it again.
        $schedule->call(fn () => DB::connection(config('cache.stores.database.connection'))
            ->table(config('cache.stores.database.table'))
            ->where('expiration', '<=', now()->getTimestamp())->delete())
            ->name('prune the cache table')
            ->when(fn (): bool => config('cache.default') === 'database')
            ->daily();
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(fn (Request $request): bool => $request->is('mcp') || $request->expectsJson());
    })->create();
