<?php

declare(strict_types=1);

namespace App\Filament\Forms;

use App\Models\User;
use Closure;
use Filament\Forms\Components\TextInput;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use SensitiveParameter;

class ConfirmPasswordInput
{
    private const int MAX_WRONG_PASSWORDS = 10;

    private const int DECAY_SECONDS = 15 * 60;

    public static function make(string $name = 'your_password'): TextInput
    {
        return TextInput::make($name)
            ->label('Your password')
            ->helperText("Confirms it's you.")
            ->password()
            ->autocomplete('current-password')
            ->required()
            ->dehydrated(false)
            ->rule(fn (): Closure => self::check(...));
    }

    private static function check(string $attribute, #[SensitiveParameter] mixed $value, Closure $fail): void
    {
        /** @var User $user */
        $user = Auth::user();
        $key = "confirm-password:{$user->id}";

        // Counted before the slow check, so requests sent together can't all get past the limit.
        if (RateLimiter::hit($key, self::DECAY_SECONDS) > self::MAX_WRONG_PASSWORDS) {
            $fail('Too many wrong passwords. Try again in '.Str::plural('minute', max(1, (int) ceil(RateLimiter::availableIn($key) / 60)), prependCount: true).'.');

            return;
        }

        if (! is_string($value) || ! Hash::check($value, (string) $user->password)) {
            $fail('That password is wrong.');

            return;
        }

        RateLimiter::clear($key);
    }
}
