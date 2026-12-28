<?php

declare(strict_types=1);

namespace App\Filament\Auth;

use App\Actions\Activity\RecordActivity;
use App\Enums\ActivityEvent;
use App\Models\User;
use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\Pages\Login as BaseLogin;
use Filament\Forms\Components\Checkbox;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Support\Components\Attributes\Exposed;
use Filament\Support\Components\Attributes\Unexposed;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

class Login extends BaseLogin
{
    private const int MAX_WRONG_PASSWORDS = 10;

    private const int MAX_WRONG_CODES = 10;

    private const int DECAY_SECONDS = 15 * 60;

    #[Unexposed]
    public function getHeading(): string|Htmlable|null
    {
        return filled($this->userUndertakingMultiFactorAuthentication)
            ? 'Enter your verification code'
            : 'Sign in to Tarmac';
    }

    #[Unexposed]
    public function getSubheading(): string|Htmlable|null
    {
        return filled($this->userUndertakingMultiFactorAuthentication)
            ? 'Open your authenticator app and enter the six-digit code.'
            : 'Enter your email address and password to continue.';
    }

    #[Exposed]
    public function authenticate(): ?LoginResponse
    {
        $email = $this->data['email'] ?? null;
        $email = is_string($email) ? Str::lower(trim($email)) : '';
        $key = $this->accountRateLimitKey(User::query()->where('email', $email)->first(), $email);

        if (! $this->isSubmittingMultiFactorChallenge() && RateLimiter::tooManyAttempts($key, self::MAX_WRONG_PASSWORDS)) {
            return $this->refuseForNow($key);
        }

        $user = $this->getUserUndertakingMultiFactorAuthentication();
        $codeKey = $user instanceof User ? "two-factor:user:{$user->id}" : '';

        if ($user instanceof User && RateLimiter::tooManyAttempts($codeKey, self::MAX_WRONG_CODES)) {
            return $this->refuseForNow($codeKey);
        }

        try {
            $response = parent::authenticate();
        } catch (ValidationException $exception) {
            if ($user instanceof User
                && Arr::first(array_keys($exception->errors()), fn (string $field): bool => str_starts_with($field, 'data.multiFactor.')) !== null
                && RateLimiter::hit($codeKey, self::DECAY_SECONDS) === self::MAX_WRONG_CODES) {
                app(RecordActivity::class)->handle(ActivityEvent::TwoFactorLocked, $user, $user);
            }

            throw $exception;
        }

        if ($response) {
            RateLimiter::clear($key);

            if ($codeKey !== '') {
                RateLimiter::clear($codeKey);
            }
        }

        return $response;
    }

    private function refuseForNow(string $key): null
    {
        $this->resetErrorBag();
        $this->getRateLimitedNotification(new TooManyRequestsException(
            static::class,
            'authenticate',
            (string) request()->ip(),
            RateLimiter::availableIn($key),
        ))?->send();

        return null;
    }

    protected function getRateLimitedNotification(TooManyRequestsException $exception): ?Notification
    {
        return parent::getRateLimitedNotification($exception)
            ?->body('Try again in '.Str::plural('minute', max(1, (int) $exception->minutesUntilAvailable), prependCount: true).'.');
    }

    protected function getRememberFormComponent(): Component
    {
        return Checkbox::make('remember')->label('Keep me signed in on this device');
    }

    /**
     * @param  array<string, mixed>  $credentials
     */
    protected function fireFailedEvent(Guard $guard, ?Authenticatable $user, #[SensitiveParameter] array $credentials): void
    {
        RateLimiter::hit($this->accountRateLimitKey($user, $credentials['email']), self::DECAY_SECONDS);

        parent::fireFailedEvent($guard, $user, $credentials);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function getCredentialsFromFormData(#[SensitiveParameter] array $data): array
    {
        return [
            'email' => Str::lower($data['email']),
            'password' => $data['password'],
        ];
    }

    /**
     * MySQL finds the same person under several spellings of an address, so the
     * typed address only counts when it belongs to nobody.
     */
    private function accountRateLimitKey(?Authenticatable $user, string $email): string
    {
        return $user instanceof User ? $user->loginRateLimitKey() : 'login:'.hash('sha256', $email);
    }
}
