<?php

declare(strict_types=1);

use App\Actions\Projects\SetProjectIcon;
use App\Backups\Backups;
use App\Models\Card;
use App\Models\Project;
use App\Models\User;
use App\Models\Webhook;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Backup\Events\BackupManifestWasCreated;
use Spatie\Backup\Notifications\Notifiable;
use Spatie\Backup\Notifications\Notifications\BackupHasFailedNotification;

use function Pest\Laravel\artisan;
use function Pest\Laravel\travelTo;

const BACKUP_PASSWORD = 'a-long-password-for-backups';

/**
 * Makes an empty database and uses it. The one the tests normally use is in memory, or hidden in a transaction,
 * so mysqldump and sqlite3 can't read it.
 */
function useNewDatabase(string $name): void
{
    $driver = DB::connection()->getDriverName();
    $config = config("database.connections.{$driver}");

    if ($driver === 'sqlite') {
        $config['database'] = test()->folder."/{$name}.sqlite";
        touch($config['database']);
    } else {
        $config['database'] = config('database.connections.mysql.database')."_{$name}";
        config(['database.connections.maker' => [...$config, 'database' => null]]);
        DB::connection('maker')->statement("DROP DATABASE IF EXISTS `{$config['database']}`");
        DB::connection('maker')->statement("CREATE DATABASE `{$config['database']}`");
        test()->madeDatabases = [...test()->madeDatabases, $config['database']];
    }

    config([
        "database.connections.{$name}" => $config,
        'database.default' => $name,
        'backup.backup.source.databases' => [$name],
    ]);
}

function backupFile(): string
{
    return Storage::disk('local')->path((string) app(Backups::class)->newest());
}

beforeEach(function () {
    $this->normalDatabase = config('database.default');
    $this->madeDatabases = [];
    $this->folder = sys_get_temp_dir().'/tarmac-backups-'.bin2hex(random_bytes(4));
    mkdir($this->folder);
    Storage::fake('local');
    Storage::fake('public');

    config([
        'tarmac.backup_disk' => 'local',
        'backup.backup.password' => BACKUP_PASSWORD,
        'backup.backup.temporary_directory' => "{$this->folder}/temp",
        'backup.backup.source.files.include' => [Storage::disk('local')->path('attachments')],
        'backup.backup.source.files.relative_path' => Storage::disk('local')->path(''),
    ]);
    app()->forgetScopedInstances();
});

afterEach(function () {
    foreach ($this->madeDatabases as $database) {
        DB::connection('maker')->statement("DROP DATABASE `{$database}`");
    }

    config(['database.default' => $this->normalDatabase]);
    File::deleteDirectory($this->folder);
});

it('restores a backup into an empty database, with the attachments and project icons', function () {
    useNewDatabase('source');
    artisan('migrate')->assertSuccessful();
    $user = User::factory()->admin()->create(['email' => 'ada@example.com']);
    $card = Card::factory()->create(['title' => "Zoë's 🛬 card; -- \"quoted\"\nline two"]);
    $attachment = 'attachments/'.Str::uuid();
    Storage::disk('local')->put($attachment, 'The content');
    Storage::disk('local')->put('attachments/.DS_Store', 'Not an attachment');
    $icon = app(SetProjectIcon::class)->handle($user, Project::factory()->create(), streamOf(png()));
    $secret = Webhook::factory()->create()->secret;

    artisan('tarmac:backup')->assertSuccessful();
    $file = "{$this->folder}/backup.zip";
    copy(backupFile(), $file);
    Storage::disk('local')->deleteDirectory('attachments');

    // A restore that was killed left this behind.
    File::ensureDirectoryExists(storage_path('app/restore-temp/old'));

    foreach (['newest' => null, 'named' => $file] as $name => $path) {
        useNewDatabase($name);
        artisan('tarmac:restore', array_filter(['file' => $path]))
            ->expectsOutputToContain('Attachments put back: 2')
            ->assertSuccessful();

        expect(Card::sole())->title->toBe($card->title)->id->toBe($card->id)
            ->and(User::query()->find($user->id)?->email)->toBe('ada@example.com')
            ->and(Webhook::sole()->secret)->toBe($secret)
            ->and(Storage::disk('local')->get($attachment))->toBe('The content')
            ->and(Storage::disk('local')->get((string) Project::query()->find($icon->id)?->icon_path))->toBe(png());
    }

    expect(file_exists(storage_path('app/restore-temp')))->toBeFalse()
        ->and(file_exists("{$this->folder}/temp/temp"))->toBeFalse();
});

it('says so when the backup was made with another APP_KEY', function () {
    useNewDatabase('source');
    artisan('migrate')->assertSuccessful();
    Webhook::factory()->create();
    artisan('tarmac:backup')->assertSuccessful();

    useNewDatabase('target');
    $encrypter = new Encrypter(random_bytes(32), 'AES-256-CBC');
    Crypt::swap($encrypter);
    app()->instance('encrypter', $encrypter);

    artisan('tarmac:restore')->expectsOutputToContain('APP_KEY')->assertFailed();
});

it('encrypts everything in a backup', function () {
    useNewDatabase('source');
    artisan('migrate')->assertSuccessful();
    Storage::disk('local')->put('attachments/'.Str::uuid(), 'The content');
    artisan('tarmac:backup')->assertSuccessful();

    $zip = new ZipArchive;
    $zip->open(backupFile());

    expect($zip->numFiles)->toBe(3);
    foreach ([0, 1, 2] as $index) {
        expect($zip->statIndex($index)['encryption_method'])->toBe(ZipArchive::EM_AES_256)
            ->and(@$zip->getFromIndex($index))->toBeFalse();
    }
});

it('makes no backup without a long password or a disk', function (array $settings, string $message) {
    config($settings);
    app()->forgetScopedInstances();

    artisan('tarmac:backup')->expectsOutputToContain($message)->assertFailed();
    artisan('backup:run')->assertFailed();

    expect(Storage::disk('local')->allFiles())->toBe([])->and(Storage::disk('public')->allFiles())->toBe([]);
})->with([
    'no password' => [['backup.backup.password' => null], 'TARMAC_BACKUP_PASSWORD'],
    'short password' => [['backup.backup.password' => 'too-short'], 'TARMAC_BACKUP_PASSWORD'],
    'off' => [['tarmac.backup_disk' => null], 'TARMAC_BACKUP_DISK'],
    'unknown disk' => [['tarmac.backup_disk' => 'public'], 'TARMAC_BACKUP_DISK'],
]);

it('restores nothing into a database that is not empty', function () {
    $card = Card::factory()->create();

    artisan('tarmac:restore', ['file' => 'backup.zip'])->expectsOutputToContain('isn\'t empty')->assertFailed();

    expect(Card::sole()->id)->toBe($card->id);
});

it('restores nothing from a file it can\'t trust', function (Closure $change, string $message) {
    useNewDatabase('source');
    artisan('migrate')->assertSuccessful();
    Storage::disk('local')->put('attachments/00000000-0000-0000-0000-000000000001', 'CREATE TABLE planted (id INTEGER);');
    Storage::disk('local')->put('attachments/00000000-0000-0000-0000-000000000002', 'Another file');
    artisan('tarmac:backup')->assertSuccessful();
    $file = "{$this->folder}/backup.zip";
    copy(backupFile(), $file);
    Storage::disk('local')->deleteDirectory('attachments');
    $change($file);
    useNewDatabase('target');

    artisan('tarmac:restore', ['file' => $file])->expectsOutputToContain($message)->assertFailed();

    expect(Schema::getTables(Schema::getCurrentSchemaListing()))->toBe([])
        ->and(Storage::disk('local')->allFiles('attachments'))->toBe([]);
})->with(function () {
    $inZip = fn (Closure $change) => function (string $file) use ($change): void {
        $zip = new ZipArchive;
        $zip->open($file);
        $zip->setPassword(BACKUP_PASSWORD);
        $change($zip);
        $zip->close();
    };
    $dump = fn (ZipArchive $zip): string => collect(range(0, $zip->numFiles - 1))->map(fn (int $index) => $zip->getNameIndex($index))->sole(fn (string $name): bool => str_starts_with($name, 'db-dumps/'));

    return [
        'missing' => [unlink(...), 'Can\'t open'],
        'not a zip' => [fn (string $file) => file_put_contents($file, 'text'), 'Can\'t open'],
        'another password' => [fn () => config(['backup.backup.password' => 'another-password-for-backups']), 'The password is wrong'],
        'without the signed list' => [$inZip(fn (ZipArchive $zip) => $zip->deleteName('contents.txt')), 'isn\'t a backup that Tarmac made'],
        'with another list' => [$inZip(fn (ZipArchive $zip) => $zip->addFromString('contents.txt', "signature\n{\"made_at\":1,\"files\":{}}")), 'was changed after it was made'],
        'an attachment as the database' => [$inZip(function (ZipArchive $zip) use ($dump): void {
            $name = $dump($zip);
            $zip->deleteName($name);
            $zip->renameName('attachments/00000000-0000-0000-0000-000000000001', $name);
        }), 'was changed after it was made'],
        'attachments that swapped names' => [$inZip(function (ZipArchive $zip): void {
            $zip->renameName('attachments/00000000-0000-0000-0000-000000000001', 'x');
            $zip->renameName('attachments/00000000-0000-0000-0000-000000000002', 'attachments/00000000-0000-0000-0000-000000000001');
            $zip->renameName('x', 'attachments/00000000-0000-0000-0000-000000000002');
        }), 'was changed after it was made'],
    ];
});

it('refuses a backup from another kind of database', function () {
    useNewDatabase('source');
    artisan('migrate')->assertSuccessful();
    artisan('tarmac:backup')->assertSuccessful();
    config(['database.connections.other' => ['driver' => 'mariadb', 'database' => 'x', 'host' => '127.0.0.1']]);
    Schema::partialMock()->shouldReceive('getCurrentSchemaListing', 'getTables')->andReturn([]);
    config(['database.default' => 'other']);

    artisan('tarmac:restore')->expectsOutputToContain('another kind of database')->assertFailed();
});

it('makes no backup of a SQLite database that it can\'t read', function () {
    useNewDatabase('source');
    artisan('migrate')->assertSuccessful();
    Card::factory()->create();
    $other = new PDO('sqlite:'.config('database.connections.source.database'));
    $other->exec('BEGIN EXCLUSIVE');

    artisan('tarmac:backup')->expectsOutputToContain('couldn\'t read the whole database')->assertFailed();

    expect(Storage::disk('local')->allFiles())->toBe([]);
})->skip(fn (): bool => DB::connection()->getDriverName() !== 'sqlite', 'mysqldump reports this itself.');

it('keeps the database private while it makes a backup', function () {
    useNewDatabase('source');
    artisan('migrate')->assertSuccessful();
    $modes = [];
    Event::listen(function (BackupManifestWasCreated $event) use (&$modes): void {
        foreach ([dirname($event->manifest->path()), ...$event->manifest->files()] as $path) {
            $modes[] = fileperms($path) & 0077;
        }
    });

    $umask = umask();
    artisan('tarmac:backup')->assertSuccessful();

    expect($modes)->toHaveCount(3)->each->toBe(0)->and(umask())->toBe($umask);
});

it('needs the password and a backup to restore', function () {
    useNewDatabase('target');

    artisan('tarmac:restore')->expectsOutputToContain('There is no backup')->assertFailed();
    config(['tarmac.backup_disk' => null]);
    artisan('tarmac:restore')->expectsOutputToContain('Name the file')->assertFailed();
    config(['backup.backup.password' => null]);
    artisan('tarmac:restore')->expectsOutputToContain('TARMAC_BACKUP_PASSWORD')->assertFailed();
});

it('removes backups after the days they are kept, but never the newest', function () {
    travelTo('2027-01-31 02:00:00');
    $old = 'backups/2027-01-16-02-00-00.zip';
    $recent = 'backups/2027-01-18-02-00-00.zip';
    Storage::disk('local')->put($old, 'zip');
    Storage::disk('local')->put($recent, 'zip');

    artisan('backup:clean')->assertSuccessful();
    expect(Storage::disk('local')->files('backups'))->toBe([$recent]);

    travelTo('2028-01-31 02:00:00');
    app()->forgetScopedInstances();
    artisan('backup:clean')->assertSuccessful();
    expect(Storage::disk('local')->files('backups'))->toBe([$recent]);
});

it('emails about a failed backup when an address is set', function (array $channels, int $count, array $settings) {
    Notification::fake();
    config([
        ...$settings,
        'backup.notifications.notifications.'.BackupHasFailedNotification::class => $channels,
        'backup.notifications.mail.to' => 'ops@example.com',
    ]);
    app()->forgetScopedInstances();

    artisan('tarmac:backup')->assertFailed();

    Notification::assertSentTimes(BackupHasFailedNotification::class, $count);
    $count === 0 || Notification::assertSentTo(new Notifiable, BackupHasFailedNotification::class, fn ($notification, array $channels): bool => $channels === ['mail']);
})->with([
    'address' => [['mail'], 1, ['backup.backup.source.databases' => ['missing']]],
    'address, and no password' => [['mail'], 1, ['backup.backup.password' => null]],
    'no address' => [[], 0, ['backup.backup.source.databases' => ['missing']]],
]);

it('runs every night, but only when a disk is set', function (?string $disk, bool $runs) {
    config(['tarmac.backup_disk' => $disk]);
    artisan('schedule:list')->assertSuccessful();

    $event = collect(app(Schedule::class)->events())->sole(fn (ScheduledEvent $event): bool => str_contains((string) $event->command, 'tarmac:backup'));

    expect($event->expression)->toBe('0 2 * * *')->and($event->filtersPass(app()))->toBe($runs);
})->with([
    [null, false],
    ['s3', true],
]);

it('takes its settings from .env, and is off without them', function (array $env, array $expected) {
    $settings = Process::path(base_path())->env(['APP_ENV' => 'testing', ...$env])->run([
        PHP_BINARY, '-r', '
            require "vendor/autoload.php";
            $app = require "bootstrap/app.php";
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            echo json_encode([
                config("tarmac.backup_disk"),
                config("backup.backup.destination.disks"),
                config("backup.backup.password"),
                count(config("backup.backup.source.files.include")),
                config("backup.cleanup.default_strategy.keep_all_backups_for_days"),
                config("backup.notifications.notifications")[Spatie\Backup\Notifications\Notifications\BackupHasFailedNotification::class],
                app(Spatie\Backup\Config\Config::class)->notifications->mail->to,
            ]);
        ',
    ]);

    expect(json_decode($settings->output(), true))->toBe($expected);
})->with([
    'nothing' => [[], [null, ['local'], null, 1, 14, [], 'nobody@example.com']],
    'everything' => [
        ['TARMAC_BACKUP_DISK' => 's3', 'TARMAC_BACKUP_PASSWORD' => BACKUP_PASSWORD, 'TARMAC_BACKUP_DAYS' => '30', 'TARMAC_BACKUP_EMAIL' => 'ops@example.com', 'TARMAC_ATTACHMENT_DISK' => 's3'],
        ['s3', ['s3'], BACKUP_PASSWORD, 0, 30, ['mail'], 'ops@example.com'],
    ],
    'a wrong address' => [['TARMAC_BACKUP_EMAIL' => 'ops'], [null, ['local'], null, 1, 14, [], 'nobody@example.com']],
]);
