<?php

declare(strict_types=1);

namespace App\Providers;

use App\Actions\Activity\RecordActivity;
use App\Enums\ActivityEvent;
use App\Http\Middleware\Authenticate;
use App\Http\Middleware\ThrottleFailedTokens;
use App\Models\Agent;
use App\Models\BoardList;
use App\Models\Card;
use App\Models\Label;
use App\Models\McpClient;
use App\Models\Project;
use App\Models\User;
use App\Notifications\ResetPasswordNotification;
use Filament\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Laravel\Sanctum\Events\TokenAuthenticated;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(ResetPassword::class, ResetPasswordNotification::class);
    }

    public function boot(): void
    {
        URL::forceHttps($this->app->isProduction());

        TrustProxies::at(config()->string('tarmac.trusted_proxies'));

        Relation::enforceMorphMap([
            'agent' => Agent::class,
            'card' => Card::class,
            'label' => Label::class,
            'list' => BoardList::class,
            'project' => Project::class,
            'token' => McpClient::class,
            'user' => User::class,
        ]);

        Password::defaults(fn (): Password => Password::min(12));

        RateLimiter::for('mcp', fn (Request $request): Limit => Limit::perMinute(config()->integer('tarmac.mcp_calls_per_minute'))
            ->by((string) $request->user()?->getAuthIdentifier())
            ->response(fn (Request $request, array $headers) => ThrottleFailedTokens::tooMany('Too many calls.', (int) $headers['Retry-After'])));

        Event::listen(function (TokenAuthenticated $event): void {
            // Sanctum saves the token right after this, with the time it was used.
            $event->token->forceFill(['last_used_ip' => request()->ip()]);
        });

        Event::listen(function (Login $event): void {
            if ($event->user instanceof User) {
                session()->put(Authenticate::SESSION_KEY, $event->user->session_version);
            }
        });

        Event::listen(function (PasswordReset $event): void {
            if ($event->user instanceof User) {
                app(RecordActivity::class)->handle(ActivityEvent::UserPasswordReset, $event->user, $event->user);
            }
        });
    }
}
