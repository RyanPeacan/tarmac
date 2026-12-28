<?php

declare(strict_types=1);

use App\Http\Controllers\ApproveAppController;
use App\Http\Middleware\AlwaysAskToConnect;
use App\Http\Middleware\ThrottleFailedTokens;
use App\Mcp\Servers\TarmacServer;
use Filament\Auth\MultiFactor\Http\Middleware\EnsureMultiFactorAuthenticationIsEnabled;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Mcp\Server\Http\Controllers\OAuthRegisterController;
use Laravel\Passport\Http\Controllers\AccessTokenController;
use Laravel\Passport\Http\Controllers\AuthorizationController;
use Laravel\Passport\Http\Controllers\DenyAuthorizationController;

Mcp::web('/mcp', TarmacServer::class)->middleware([ThrottleFailedTokens::class, 'auth:mcp,connected-app', 'throttle:mcp']);

Mcp::oauthRoutes(registration: false);

// Passport's own routes are off. These keep the names that it and laravel/mcp look for.
Route::prefix('oauth')->group(function (): void {
    Route::post('/register', OAuthRegisterController::class)->middleware('throttle:10,1,oauth-register')->name('mcp.oauth.register');
    Route::post('/token', [AccessTokenController::class, 'issueToken'])->middleware('throttle:60,1,oauth-token')->name('passport.token');

    $panel = Filament::getPanel('app');

    Route::prefix('authorize')->name('passport.authorizations.')->middleware([
        ...$panel->getMiddleware(),
        ...$panel->getAuthMiddleware(),
        EnsureMultiFactorAuthenticationIsEnabled::class,
    ])->group(function (): void {
        Route::get('/', [AuthorizationController::class, 'authorize'])->middleware(AlwaysAskToConnect::class)->name('authorize');
        Route::post('/', ApproveAppController::class)->name('approve');
        Route::delete('/', [DenyAuthorizationController::class, 'deny'])->name('deny');
    });
});
