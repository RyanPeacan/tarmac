<?php

declare(strict_types=1);

namespace App\Filament\Auth;

use App\Models\User;
use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\Pages\Login as BaseLogin;
use Filament\Forms\Components\Checkbox;
use Filament\Schemas\Components\Component;
use Filament\Support\Components\Attributes\Exposed;
use Filament\Support\Components\Attributes\Unexposed;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use SensitiveParameter;

class Login extends BaseLogin
{
    private const int MAX_WRONG_PASSWORDS = 10;

    private const int WRONG_PASSWORDS_DECAY_SECONDS = 15 * 60;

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
            $this->getRateLimitedNotification(new TooManyRequestsException(
                static::class,
                'authenticate',
                (string) request()->ip(),
                RateLimiter::availableIn($key),
            ))?->send();

            return null;
        }

        $response = parent::authenticate();

        if ($response) {
            RateLimiter::clear($key);
        }

        return $response;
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
        RateLimiter::hit($this->accountRateLimitKey($user, $credentials['email']), self::WRONG_PASSWORDS_DECAY_SECONDS);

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
