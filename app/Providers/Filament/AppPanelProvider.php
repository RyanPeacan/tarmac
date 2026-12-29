<?php

declare(strict_types=1);

namespace App\Providers\Filament;

use App\Filament\Auth\AcceptInvite;
use App\Filament\Auth\EditProfile;
use App\Filament\Auth\Login;
use App\Filament\Auth\RequestPasswordReset;
use App\Filament\AvatarProviders\InitialsAvatarProvider;
use App\Filament\GlobalSearch\SearchProvider;
use App\Filament\Resources\ConnectedApps\ConnectedAppResource;
use App\Http\Controllers\AttachmentController;
use App\Http\Controllers\ProjectIconController;
use App\Http\Middleware\Authenticate;
use Filament\Actions\Action;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Auth\MultiFactor\Http\Middleware\EnsureMultiFactorAuthenticationIsEnabled;
use Filament\FontProviders\LocalFontProvider;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\View\View;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AppPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('app')
            ->path('')
            ->viteTheme('resources/css/app.css')
            ->brandLogo(fn (): View => view('components.brand-logo'))
            ->brandLogoHeight('1.625rem')
            ->favicon(asset('favicon.svg'))
            ->font('DM Sans', provider: LocalFontProvider::class)
            ->monoFont('JetBrains Mono', provider: LocalFontProvider::class)
            ->topNavigation()
            ->globalSearch(SearchProvider::class)
            ->breadcrumbs(false)
            ->maxContentWidth(Width::SixExtraLarge)
            ->login(Login::class)
            ->passwordReset(RequestPasswordReset::class)
            ->profile(EditProfile::class, isSimple: false)
            ->userMenuItems([
                Action::make('connected-apps')
                    ->label('Connected apps')
                    ->icon(Heroicon::OutlinedPuzzlePiece)
                    ->url(fn (): string => ConnectedAppResource::getUrl()),
            ])
            ->multiFactorAuthentication(
                AppAuthentication::make()->recoverable()->codeWindow(1),
                isRequired: true,
            )
            ->routes(fn () => Route::get('/invite/{token}', AcceptInvite::class)
                ->middleware('throttle:30,1')
                ->name('invite'))
            ->authenticatedRoutes(fn () => Route::middleware(EnsureMultiFactorAuthenticationIsEnabled::class)->group(function (): void {
                Route::get('/attachments/{attachment}', [AttachmentController::class, 'show'])->where('attachment', '\d{1,18}')->name('attachments.show');
                Route::put('/cards/{cardKey}/attachments', [AttachmentController::class, 'store'])->middleware('throttle:120,1,attachments')->name('attachments.store');
                Route::get('/projects/{project}/icon', [ProjectIconController::class, 'show'])->where('project', '\d{1,18}')->name('project-icons.show');
                Route::put('/projects/{project}/icon', [ProjectIconController::class, 'store'])->where('project', '\d{1,18}')->middleware('throttle:30,1,project-icons')->name('project-icons.store');
            }))
            ->defaultAvatarProvider(InitialsAvatarProvider::class)
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->middleware([
                DisableBladeIconComponents::class,
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                AuthenticateSession::class,
                SubstituteBindings::class,
                DispatchServingFilamentEvent::class,
            ])
            ->persistentMiddleware([
                EnsureMultiFactorAuthenticationIsEnabled::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ], isPersistent: true);
    }
}
