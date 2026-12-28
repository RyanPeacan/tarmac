<?php

declare(strict_types=1);

namespace App\Providers;

use App\Actions\Activity\RecordActivity;
use App\Backups\Backups;
use App\Backups\Contents;
use App\Enums\ActivityEvent;
use App\Exceptions\BackupRefusedException;
use App\Http\Middleware\Authenticate;
use App\Http\Middleware\ThrottleFailedTokens;
use App\Http\Responses\ApprovalPage;
use App\Mcp\FindConnectedApp;
use App\Models\AdminToken;
use App\Models\Agent;
use App\Models\BoardList;
use App\Models\Card;
use App\Models\CardLink;
use App\Models\Comment;
use App\Models\ConnectedApp;
use App\Models\Label;
use App\Models\McpClient;
use App\Models\Project;
use App\Models\User;
use App\Models\Webhook;
use App\Notifications\ResetPasswordNotification;
use Carbon\CarbonInterval;
use Filament\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Mail\Markdown;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Laravel\Passport\Contracts\AuthorizationViewResponse;
use Laravel\Passport\Passport;
use Laravel\Sanctum\Events\TokenAuthenticated;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;
use Livewire\Component;
use Spatie\Backup\Events\BackupManifestWasCreated;
use Spatie\Backup\Events\DumpingDatabase;

use function Livewire\on;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(ResetPassword::class, ResetPasswordNotification::class);
        $this->app->bind(AuthorizationViewResponse::class, ApprovalPage::class);

        Passport::ignoreRoutes();
        Passport::$deviceCodeGrantEnabled = false;
    }

    public function boot(): void
    {
        URL::forceHttps($this->app->isProduction());

        TrustProxies::at(config()->string('tarmac.trusted_proxies'));

        // Without this, a person's name could put a link in an email.
        Markdown::withSecuredEncoding();

        Passport::tokensExpireIn(CarbonInterval::hour());
        Passport::refreshTokensExpireIn(CarbonInterval::days(ConnectedApp::DAYS_WITHOUT_USE));
        Auth::viaRequest('connected-app', app(FindConnectedApp::class));

        Relation::enforceMorphMap([
            'admin_token' => AdminToken::class,
            'agent' => Agent::class,
            'app' => ConnectedApp::class,
            'card' => Card::class,
            'comment' => Comment::class,
            'label' => Label::class,
            'link' => CardLink::class,
            'list' => BoardList::class,
            'project' => Project::class,
            'token' => McpClient::class,
            'user' => User::class,
            'webhook' => Webhook::class,
        ]);

        Password::defaults(fn (): Password => Password::min(12));

        RateLimiter::for('mcp', fn (Request $request): Limit => Limit::perMinute(config()->integer('tarmac.mcp_calls_per_minute'))
            ->by($request->user() === null ? '' : $request->user()::class.$request->user()->getAuthIdentifier())
            ->response(fn (Request $request, array $headers) => ThrottleFailedTokens::tooMany('Too many calls.', (int) $headers['Retry-After'])));

        Sanctum::authenticateAccessTokensUsing(fn (PersonalAccessToken $token, bool $isValid): bool => $isValid
            && (! $token->tokenable instanceof AdminToken || $token->tokenable->worksFrom(request()->ip())));

        // Every page can hand out an address for temporary files, which nothing here uses or removes.
        on('call', fn (Component $component, string $method) => abort_if($method === '_startUpload', 403));

        Event::listen(function (TokenAuthenticated $event): void {
            // Sanctum saves the token right after this, with the time it was used.
            $event->token->forceFill(['last_used_ip' => request()->ip()]);
        });

        Event::listen(function (Login $event): void {
            if ($event->user instanceof User) {
                session()->put(Authenticate::SESSION_KEY, $event->user->session_version);
            }
        });

        // These run inside the package's backup, so that a backup that is refused is reported like any other failure.
        Event::listen(function (DumpingDatabase $event): void {
            $problem = app(Backups::class)->problem();
            throw_if($problem !== null, BackupRefusedException::class, $problem);
        });

        Event::listen(fn (BackupManifestWasCreated $event) => app(Contents::class)->addTo($event->manifest));

        Event::listen(function (PasswordReset $event): void {
            if ($event->user instanceof User) {
                $event->user->disconnectApps();
                $event->user->revokeAdminTokens();
                app(RecordActivity::class)->handle(ActivityEvent::UserPasswordReset, $event->user, $event->user);
            }
        });
    }
}
