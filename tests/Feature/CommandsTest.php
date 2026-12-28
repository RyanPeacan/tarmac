<?php

declare(strict_types=1);

use App\Enums\ActivityEvent;
use App\Models\Activity;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

use function Pest\Laravel\artisan;

it('creates the first admin', function () {
    artisan('tarmac:install')
        ->expectsQuestion('Your name', 'Ada')
        ->expectsQuestion('Your email address', 'Ada@example.com')
        ->expectsQuestion('Choose a password', 'a-long-password')
        ->assertSuccessful();

    expect(User::sole())
        ->email->toBe('ada@example.com')
        ->isAdmin()->toBeTrue()
        ->app_authentication_secret->toBeNull()
        ->and(Activity::sole())->event->toBe(ActivityEvent::AppInstalled)->actor_id->toBeNull();
});

it('refuses to install twice', function () {
    User::factory()->admin()->deactivated()->create();

    artisan('tarmac:install')->assertFailed();

    expect(User::count())->toBe(1);
});

it('lets a locked-out person back in', function () {
    $user = User::factory()->admin()->create(['email' => 'ada@example.com']);

    RateLimiter::increment($user->loginRateLimitKey(), amount: 10);

    artisan('tarmac:recover', ['email' => 'Ada@example.com'])
        ->expectsQuestion("Choose a new password for {$user->name}", 'a-new-long-password')
        ->assertSuccessful();

    expect($user->fresh())
        ->app_authentication_secret->toBeNull()
        ->app_authentication_recovery_codes->toBeNull()
        ->session_version->toBe(2)
        ->and(RateLimiter::attempts($user->loginRateLimitKey()))->toBe(0)
        ->and(Hash::check('a-new-long-password', $user->fresh()->password))->toBeTrue()
        ->and(Activity::sole()->event)->toBe(ActivityEvent::UserRecovered);
});

it('recovers only active people', function () {
    User::factory()->deactivated()->create(['email' => 'ada@example.com']);

    artisan('tarmac:recover', ['email' => 'ada@example.com'])->assertFailed();
    artisan('tarmac:recover', ['email' => 'nobody@example.com'])->assertFailed();
});
