<?php

declare(strict_types=1);

namespace App\Filament\Forms;

use App\Models\User;
use Closure;
use Filament\Forms\Components\TextInput;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use SensitiveParameter;

class ConfirmPasswordInput
{
    private const int MAX_WRONG_PASSWORDS = 5;

    public static function make(): TextInput
    {
        return TextInput::make('your_password')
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

        if (RateLimiter::tooManyAttempts($key, self::MAX_WRONG_PASSWORDS)) {
            $fail('Too many wrong passwords. Try again in a minute.');

            return;
        }

        if (! is_string($value) || ! Hash::check($value, (string) $user->password)) {
            RateLimiter::hit($key);
            $fail('That password is wrong.');
        }
    }
}
