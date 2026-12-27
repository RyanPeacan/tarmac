<?php

declare(strict_types=1);

use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Str;

use function Pest\Laravel\assertDatabaseCount;
use function Pest\Laravel\get;

it('sends visitors to the sign-in page', function () {
    get('/')->assertRedirect('/login');
    get('/login')->assertOk()->assertSee('Sign in');
});

it('answers the health check', function () {
    get('/up')->assertOk();
});

it('has no public registration', function () {
    get('/register')->assertNotFound();
});

it('runs the migrations', function () {
    User::factory()->create();

    assertDatabaseCount('users', 1);
});

it('draws avatars itself instead of asking another site', function () {
    $avatar = Filament::getUserAvatarUrl(User::factory()->make(['name' => '[Ada] (<Lovelace)']));

    expect($avatar)->toStartWith('data:image/svg+xml;base64,')
        ->and(base64_decode(Str::after($avatar, 'base64,')))->toContain('>AL</text>');
});
