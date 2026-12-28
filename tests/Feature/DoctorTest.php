<?php

declare(strict_types=1);

use App\Console\Commands\DoctorCommand;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Symfony\Component\Console\Output\BufferedOutput;

use function Pest\Laravel\artisan;
use function Pest\Laravel\travel;

/**
 * @param  array<string, string>  $headers
 */
function siteAnswers(int $status, array $headers = ['X-Robots-Tag' => 'noindex']): void
{
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake(['https://tarmac.example.com/up' => Http::response('', $status, $headers)]);
}

beforeEach(function () {
    app()->instance('env', 'production');
    Storage::fake('local');
    Storage::disk('local')->put('backups/'.now()->subHours(20)->format('Y-m-d-H-i-s').'.zip', 'zip');
    config([
        'app.url' => 'https://tarmac.example.com',
        'app.debug' => false,
        'queue.default' => 'database',
        'tarmac.sends_email' => true,
        'mail.from.address' => 'tarmac@example.org',
        'tarmac.backup_disk' => 'local',
        'backup.backup.password' => 'a-long-password-for-backups',
    ]);
    siteAnswers(200);
    Cache::forever(DoctorCommand::SCHEDULER_RAN_AT, now()->getTimestamp());
    Sleep::fake();
    Sleep::whenFakingSleep(fn () => Artisan::call('queue:work', ['--once' => true, '--quiet' => true]));
});

it('finds no problems on a server that is set up well', function () {
    artisan('tarmac:doctor')
        ->expectsOutputToContain('No problems found.')
        ->doesntExpectOutputToContain('PROBLEM')
        ->assertSuccessful();

    expect(Storage::disk('local')->files())->toBe([])->and(DB::table('jobs')->count())->toBe(0);
});

it('finds a problem and says how to fix it', function (Closure $cause, string $message) {
    $cause();

    artisan('tarmac:doctor')
        ->expectsOutputToContain('PROBLEM')
        ->expectsOutputToContain($message)
        ->assertFailed();
})->with([
    'not production' => [fn () => app()->instance('env', 'local'), 'Set it to production'],
    'no https' => [fn () => config(['app.url' => 'http://tarmac.example.com']), 'has to start with https://'],
    'unreachable' => [function () {
        Http::swap(new Factory);
        Http::fake(fn () => throw new ConnectionException('cURL error 60: SSL certificate problem'));
    }, 'SSL certificate problem'],
    'redirect loop' => [fn () => siteAnswers(308, ['Location' => 'https://tarmac.example.com/up']), 'TARMAC_TRUSTED_PROXIES'],
    'maintenance mode' => [function () {
        app()->instance(MaintenanceMode::class, Mockery::mock(MaintenanceMode::class, ['active' => true]));
        // A worker really waits then.
        Sleep::fake();
    }, 'php artisan up'],
    'server error' => [fn () => siteAnswers(500), 'answers with status 500'],
    'another site' => [fn () => siteAnswers(200, []), 'Something other than Tarmac'],
    'debug mode' => [fn () => config(['app.debug' => true]), 'APP_DEBUG=false'],
    'no database' => [fn () => config([
        'database.connections.gone' => ['driver' => 'sqlite', 'database' => '/missing/database.sqlite'],
        'database.default' => 'gone',
    ]), 'Check the DB_* settings'],
    'old tables' => [fn () => DB::table('migrations')->where('id', DB::table('migrations')->max('id'))->delete(), 'php artisan migrate --force'],
    'no worker' => [fn () => Sleep::fake(), 'php artisan queue:work'],
    'queue without a worker' => [fn () => config(['queue.default' => 'sync']), 'Set it to database'],
    'scheduler never ran' => [fn () => Cache::forget(DoctorCommand::SCHEDULER_RAN_AT), 'php artisan schedule:run'],
    'scheduler stopped' => [fn () => Cache::forever(DoctorCommand::SCHEDULER_RAN_AT, now()->subMinutes(4)->getTimestamp()), 'php artisan schedule:run'],
    'example sender' => [fn () => config(['mail.from.address' => 'hello@example.com']), 'MAIL_FROM_ADDRESS'],
    'no email service' => [fn () => config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 1]), 'Check the MAIL_* settings'],
    'storage' => [fn () => Storage::shouldReceive('disk')->andReturn(Mockery::mock(Filesystem::class, ['put' => false, 'files' => []])), 'Give storage/ to the user'],
    'no signing keys' => [function () {
        config(['passport.private_key' => null]);
        Passport::loadKeysFrom('/missing');
    }, 'php artisan passport:keys'],
    'backup password' => [fn () => config(['backup.backup.password' => null]), 'TARMAC_BACKUP_PASSWORD'],
    'unknown mailer' => [fn () => config(['mail.default' => 'smtpp']), 'Check the MAIL_* settings'],
    'unreadable MAIL_URL' => [fn () => config(['mail.default' => 'smtp', 'mail.mailers.smtp.url' => 'smtp://name:pass#word@smtp.example.com:587']), 'Check the MAIL_* settings'],
    'backup address' => [fn () => config(['tarmac.backup_email' => 'ops']), 'TARMAC_BACKUP_EMAIL'],
    'backup address without email' => [fn () => config(['tarmac.backup_email' => 'ops@example.com', 'tarmac.sends_email' => false]), 'nothing sends email'],
    'old backup' => [function () {
        travel(7)->hours();
        Cache::forever(DoctorCommand::SCHEDULER_RAN_AT, now()->getTimestamp());
    }, 'php artisan tarmac:backup'],
    'old backup with a date in the future' => [function () {
        Storage::fake('local')->put('backups/2099-01-01-00-00-00.zip', 'zip');
    }, 'php artisan tarmac:backup'],
]);

it('accepts the time of the scheduler as text, which is what Redis returns', function () {
    Cache::forever(DoctorCommand::SCHEDULER_RAN_AT, (string) now()->getTimestamp());

    artisan('tarmac:doctor')->assertSuccessful();
});

it('never shows the login of the email service', function (array $settings, string $says) {
    config(['mail.default' => 'smtp', 'mail.mailers.smtp' => ['transport' => 'smtp', ...$settings]]);
    Mail::shouldReceive('mailer->getSymfonyTransport')->andThrow(new RuntimeException('Refused "secret" with "secret-password".'));

    Artisan::call('tarmac:doctor', [], $output = new BufferedOutput);

    expect(Str::squish($output->fetch()))->toContain(rtrim("Check the MAIL_* settings in .env. {$says}", '. '))->not->toContain('secret', '-password');
})->with([
    'separate settings' => [['username' => 'secret', 'password' => 'secret-password'], 'Refused "[hidden]" with "[hidden]"'],
    'one address' => [['url' => 'smtp://secret:secret-password@smtp.example.com'], ''],
    'a mistyped address' => [['url' => 'secret:secret-password@smtp.example.com'], ''],
]);

it('accepts a server without email and backups', function () {
    config(['tarmac.sends_email' => false, 'tarmac.backup_disk' => null]);

    artisan('tarmac:doctor')
        ->expectsOutputToContain('Admins copy invite links by hand')
        ->expectsOutputToContain('Set TARMAC_BACKUP_DISK')
        ->assertSuccessful();
});

it('notes every minute that the scheduler runs', function () {
    Cache::flush();
    artisan('schedule:list')->assertSuccessful();

    $event = collect(app(Schedule::class)->events())->sole(fn (ScheduledEvent $event): bool => $event->description === 'note that the scheduler runs');
    $event->run(app());

    expect($event->expression)->toBe('* * * * *')
        ->and(Cache::get(DoctorCommand::SCHEDULER_RAN_AT))->toBe(now()->getTimestamp());
});

afterEach(function () {
    Passport::$keyPath = null;
    config(['database.default' => env('DB_CONNECTION')]);
});
