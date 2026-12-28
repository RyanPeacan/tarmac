<?php

declare(strict_types=1);

namespace App\Providers;

use App\Actions\Activity\RecordActivity;
use App\Enums\ActivityEvent;
use App\Http\Middleware\Authenticate;
use App\Models\Agent;
use App\Models\BoardList;
use App\Models\Card;
use App\Models\Label;
use App\Models\Project;
use App\Models\User;
use App\Notifications\ResetPasswordNotification;
use Filament\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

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
            'user' => User::class,
        ]);

        Password::defaults(fn (): Password => Password::min(12));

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
