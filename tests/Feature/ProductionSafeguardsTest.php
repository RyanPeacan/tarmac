<?php

declare(strict_types=1);

use App\Providers\AppServiceProvider;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Route;

use function Pest\Laravel\get;
use function Pest\Laravel\withServerVariables;

function runInProduction(string $trustedProxies = ''): void
{
    app()->instance('env', 'production');
    config([
        'app.url' => 'https://tarmac.example.com',
        'tarmac.trusted_proxies' => $trustedProxies,
    ]);
    app()->getProvider(AppServiceProvider::class)?->boot();
}

afterEach(function () {
    TrustProxies::flushState();
    Request::setTrustedHosts([]);
});

it('sends the security headers', function (string $path) {
    $response = get($path)
        ->assertHeader('X-Frame-Options', 'DENY')
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Referrer-Policy', 'same-origin');

    expect($response->headers->get('Content-Security-Policy'))
        ->toContain("default-src 'self'")
        ->toContain("frame-ancestors 'none'")
        ->toContain("object-src 'none'")
        ->toMatch("/script-src 'self' 'nonce-\w+' 'unsafe-eval';/");
})->with(['/login', '/up', '/missing']);

it('gives every script on the sign-in page the nonce from the policy', function () {
    $response = get('/login');
    preg_match("/'nonce-(\w+)'/", (string) $response->headers->get('Content-Security-Policy'), $policy);
    preg_match_all('/<script\b[^>]*>/', (string) $response->getContent(), $scripts);

    expect($scripts[0])->not->toBeEmpty()
        ->each->toContain("nonce=\"{$policy[1]}\"");
});

it('keeps the policy on server errors when debug is off', function () {
    config(['app.debug' => false]);
    Route::get('/broken', fn () => throw new RuntimeException);

    get('/broken')->assertServerError()->assertHeader('Content-Security-Policy');
});

it('redirects to https in production', function () {
    runInProduction();

    get('http://tarmac.example.com/login?next=board')->assertRedirect('https://tarmac.example.com/login?next=board');
    get('https://tarmac.example.com/login')->assertOk()->assertHeader('Strict-Transport-Security', 'max-age=31536000');
    expect(url('/login'))->toStartWith('https://');
});

it('never redirects to another host', function () {
    runInProduction();

    get('http://tarmac.example.com//attacker.example.net/login')
        ->assertRedirect('https://tarmac.example.com/attacker.example.net/login');
});

it('refuses other hosts in production', function (string $host) {
    runInProduction();

    get("https://{$host}/login")->assertBadRequest();
})->with(['attacker.example.net', 'other.tarmac.example.com']);

it('does not redirect outside production', function () {
    get('http://tarmac.example.com/login')->assertOk()->assertHeaderMissing('Strict-Transport-Security');
});

it('believes forwarded headers from trusted proxies only', function (string $proxies, int $status) {
    runInProduction($proxies);

    withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])
        ->get('http://tarmac.example.com/login', ['X-Forwarded-Proto' => 'https'])
        ->assertStatus($status);
})->with([
    'trusted' => ['10.0.0.1, 10.0.0.2', 200],
    'not trusted' => ['10.0.0.2', 308],
    'none' => ['', 308],
]);

it('ignores APP_DEBUG outside local and testing', function (string $env, string $debug) {
    $result = Process::path(base_path())
        ->env(['APP_ENV' => $env, 'APP_DEBUG' => 'true'])
        ->run([PHP_BINARY, 'artisan', 'config:show', 'app.debug']);

    expect($result->successful())->toBeTrue()
        ->and($result->output())->toContain($debug);
})->with([
    ['production', 'false'],
    ['staging', 'false'],
    ['local', 'true'],
]);
