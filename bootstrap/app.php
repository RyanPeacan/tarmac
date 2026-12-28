<?php

declare(strict_types=1);

use App\Actions\Cards\SendCardsAgain;
use App\Actions\Webhooks\QueueOverdueDeliveries;
use App\Backups\Backups;
use App\Console\Commands\DoctorCommand;
use App\Http\Middleware\RedirectToHttps;
use App\Http\Middleware\SecurityHeaders;
use App\Models\FileAddress;
use App\Models\HandledRequest;
use App\Models\WebhookDelivery;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use League\OAuth2\Server\Exception\OAuthServerException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(health: '/up')
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->redirectGuestsTo(fn (Request $request): ?string => $request->is('mcp', 'mcp/admin') ? null : route('filament.app.auth.login'));
        $middleware->trustHosts(subdomains: false);
        $middleware->prepend(SecurityHeaders::class);
        $middleware->append(RedirectToHttps::class);
    })
    ->withSchedule(function (Schedule $schedule): void {
        $schedule->command('tarmac:purge-trash')->daily();
        $schedule->command('tarmac:purge-apps')->weekly();
        $schedule->call(fn () => HandledRequest::query()->where('created_at', '<=', now()->subDay())->delete())
            ->name('forget handled requests')
            ->daily();
        $schedule->call(fn (QueueOverdueDeliveries $queueOverdue) => $queueOverdue->handle())
            ->name('queue overdue webhook deliveries')
            ->everyFiveMinutes();
        $schedule->call(fn (SendCardsAgain $sendCardsAgain) => $sendCardsAgain->handle())
            ->name('send cards again')
            ->everyMinute();
        $schedule->call(fn () => Cache::forever(DoctorCommand::SCHEDULER_RAN_AT, now()->getTimestamp()))
            ->name('note that the scheduler runs')
            ->everyMinute();
        $schedule->command('tarmac:backup')
            ->when(fn (Backups $backups): bool => $backups->areOn())
            ->dailyAt('02:00');
        $schedule->command('model:prune', ['--model' => [WebhookDelivery::class, FileAddress::class]])->daily();
        // Laravel removes an expired row only when something asks for it again.
        $schedule->call(fn () => DB::connection(config('cache.stores.database.connection'))
            ->table(config('cache.stores.database.table'))
            ->where('expiration', '<=', now()->getTimestamp())->delete())
            ->name('prune the cache table')
            ->when(fn (): bool => config('cache.default') === 'database')
            ->daily();
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Passport reports every expired token, and apps come back with one each hour.
        $exceptions->dontReport(OAuthServerException::class);
        $exceptions->shouldRenderJsonWhen(fn (Request $request): bool => $request->is('mcp', 'mcp/admin', 'files/*') || $request->expectsJson());
    })->create();
