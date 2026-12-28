<?php

declare(strict_types=1);

use App\Http\Controllers\ApproveAppController;
use App\Http\Controllers\FileAddressController;
use App\Http\Middleware\AlwaysAskToConnect;
use App\Http\Middleware\ProtectAdminServer;
use App\Http\Middleware\ThrottleFailedTokens;
use App\Mcp\Servers\AdminServer;
use App\Mcp\Servers\TarmacServer;
use Filament\Auth\MultiFactor\Http\Middleware\EnsureMultiFactorAuthenticationIsEnabled;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Mcp\Server\Http\Controllers\OAuthRegisterController;
use Laravel\Mcp\Server\Middleware\AddWwwAuthenticateHeader;
use Laravel\Passport\Http\Controllers\AccessTokenController;
use Laravel\Passport\Http\Controllers\AuthorizationController;
use Laravel\Passport\Http\Controllers\DenyAuthorizationController;

Mcp::web('/mcp', TarmacServer::class)->middleware([ThrottleFailedTokens::class, 'auth:mcp,connected-app', 'throttle:mcp']);

Route::middleware(ProtectAdminServer::class)->group(function (): void {
    Mcp::web('/mcp/admin', AdminServer::class)
        ->middleware([ThrottleFailedTokens::class, 'auth:mcp-admin', 'throttle:mcp'])
        ->withoutMiddleware(AddWwwAuthenticateHeader::class);
});

// Before laravel/mcp's own routes, which describe OAuth for any address.
foreach (['oauth-protected-resource', 'oauth-authorization-server'] as $document) {
    Route::get("/.well-known/{$document}/mcp/admin", fn () => abort(404));
}

Route::prefix('files/{secret}')->middleware('throttle:120,1,files')->controller(FileAddressController::class)->group(function (): void {
    Route::get('/', 'show')->name('files');
    Route::put('/', 'store');
});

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
