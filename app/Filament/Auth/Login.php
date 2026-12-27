<?php

declare(strict_types=1);

namespace App\Filament\Auth;

use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\Pages\Login as BaseLogin;
use Filament\Support\Components\Attributes\Exposed;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use SensitiveParameter;

class Login extends BaseLogin
{
    private const int MAX_WRONG_PASSWORDS = 10;

    private const int WRONG_PASSWORDS_DECAY_SECONDS = 15 * 60;

    #[Exposed]
    public function authenticate(): ?LoginResponse
    {
        $key = $this->accountRateLimitKey($this->data['email'] ?? null);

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

    /**
     * @param  array<string, mixed>  $credentials
     */
    protected function fireFailedEvent(Guard $guard, ?Authenticatable $user, #[SensitiveParameter] array $credentials): void
    {
        RateLimiter::hit($this->accountRateLimitKey($credentials['email']), self::WRONG_PASSWORDS_DECAY_SECONDS);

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

    private function accountRateLimitKey(mixed $email): string
    {
        return 'login:'.hash('sha256', is_string($email) ? Str::lower(trim($email)) : '');
    }
}
