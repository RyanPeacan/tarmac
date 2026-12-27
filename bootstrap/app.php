<?php

declare(strict_types=1);

use App\Http\Middleware\RedirectToHttps;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(health: '/up')
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustHosts(subdomains: false);
        $middleware->prepend(SecurityHeaders::class);
        $middleware->append(RedirectToHttps::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
