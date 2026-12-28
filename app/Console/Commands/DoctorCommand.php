<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Attachments\FileStore;
use App\Backups\Backups;
use App\Jobs\AnswerDoctor;
use Closure;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Database\MySqlConnection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Throwable;

#[Signature('tarmac:doctor')]
#[Description('Check that this server is set up well, and say how to fix what isn\'t')]
class DoctorCommand extends Command
{
    /** The cache key with the time the scheduler last ran. */
    public const string SCHEDULER_RAN_AT = 'tarmac:scheduler-ran-at';

    private const int SECONDS_TO_WAIT_FOR_WORKER = 15;

    private const int MINUTES_WITHOUT_SCHEDULER = 3;

    /** A backup runs every night and can take a while. */
    private const int HOURS_WITHOUT_BACKUP = 26;

    private bool $foundProblem = false;

    public function handle(FileStore $files, Backups $backups, Migrator $migrator): int
    {
        $this->check('HTTPS', $this->https(...));
        $this->check('Debug mode', $this->debug(...));
        $this->check('Database', fn (): ?string => $this->database($migrator));
        $this->check('Queue', $this->queue(...));
        $this->check('Scheduler', $this->scheduler(...));
        $this->check('Email', $this->email(...), config()->boolean('tarmac.sends_email')
            ? null
            : 'Admins copy invite links by hand, and people can\'t reset their own password. Set MAIL_MAILER in .env to change that.');
        $this->check('Storage', fn (): ?string => $this->storage($files));
        $this->check('Backups', fn (): ?string => $this->backups($backups), $backups->areOn()
            ? null
            : 'Set TARMAC_BACKUP_DISK in .env, unless something else backs up this server.');

        if ($this->foundProblem) {
            $this->components->error('Fix the problems above, and run "php artisan optimize && php artisan queue:restart" after changing .env.');

            return self::FAILURE;
        }

        $this->components->info('No problems found.');

        return self::SUCCESS;
    }

    /**
     * @param  Closure(): ?string  $findProblem
     * @param  string|null  $off  Why there is nothing to check, for something that is optional.
     */
    private function check(string $name, Closure $findProblem, ?string $off = null): void
    {
        try {
            $problem = $off === null ? $findProblem() : null;
        } catch (Throwable $exception) {
            $problem = 'This check stopped: '.Str::limit($exception->getMessage(), 200);
        }

        $this->components->twoColumnDetail($name, match (true) {
            $problem !== null => '<fg=red;options=bold>PROBLEM</>',
            $off !== null => '<fg=yellow;options=bold>OFF</>',
            default => '<fg=green;options=bold>OK</>',
        });

        if ($problem !== null || $off !== null) {
            $this->components->bulletList([$problem ?? $off]);
        }

        $this->foundProblem = $this->foundProblem || $problem !== null;
    }

    private function https(): ?string
    {
        $url = config()->string('app.url');

        if (! app()->isProduction()) {
            return 'APP_ENV is "'.app()->environment().'", so Tarmac doesn\'t force HTTPS. Set it to production in .env.';
        }

        if (! str_starts_with($url, 'https://')) {
            return "APP_URL is {$url}. It has to start with https:// in .env.";
        }

        // The page that is asked for below keeps working then.
        if (app()->isDownForMaintenance()) {
            return 'Tarmac is in maintenance mode. Finish the deployment, then run "php artisan up".';
        }

        try {
            $response = Http::withoutRedirecting()->timeout(10)->get(rtrim($url, '/').'/up');
        } catch (ConnectionException $exception) {
            return "This server can't reach {$url}. Check the DNS record, the certificate and the firewall. {$exception->getMessage()}";
        }

        return match (true) {
            $response->redirect() => "{$url} redirects to {$response->header('Location')}. If a proxy handles HTTPS, set TARMAC_TRUSTED_PROXIES in .env. Otherwise, make APP_URL the address without the redirect.",
            ! $response->successful() => "{$url}/up answers with status {$response->status()}. Check the web server's settings and storage/logs.",
            $response->header('X-Robots-Tag') === '' => "Something other than Tarmac answers at {$url}. Check the web server's settings.",
            default => null,
        };
    }

    private function debug(): ?string
    {
        return config()->boolean('app.debug')
            ? 'Error pages show code and settings to visitors. Set APP_DEBUG=false and APP_ENV=production in .env.'
            : null;
    }

    private function database(Migrator $migrator): ?string
    {
        try {
            $connection = DB::connection();
            $version = $connection->getServerVersion();
        } catch (Throwable $exception) {
            return "Can't connect. Check the DB_* settings in .env. {$exception->getMessage()}";
        }

        $driver = $connection->getDriverName();

        if (! in_array($driver, ['mysql', 'sqlite'], true)) {
            return "DB_CONNECTION is {$driver}. Tarmac works with mysql or sqlite.";
        }

        if ($connection instanceof MySqlConnection && ($connection->isMaria() || version_compare($version, '8.0', '<'))) {
            return "This is version {$version}. Tarmac needs MySQL 8, and isn't tested with MariaDB.";
        }

        $migrations = array_keys($migrator->getMigrationFiles([database_path('migrations'), ...$migrator->paths()]));
        $done = $migrator->repositoryExists() ? $migrator->getRepository()->getRan() : [];

        return array_diff($migrations, $done) === []
            ? null
            : 'The tables aren\'t up to date. Run "php artisan migrate --force".';
    }

    private function queue(): ?string
    {
        $connection = config()->string('queue.default');

        if (! in_array(config("queue.connections.{$connection}.driver"), ['database', 'redis', 'beanstalkd', 'sqs'], true)) {
            return "QUEUE_CONNECTION is {$connection}, which can't send webhooks again later. Set it to database in .env.";
        }

        $cacheKey = 'tarmac:doctor:'.Str::random();
        AnswerDoctor::dispatch($cacheKey);

        for ($second = 0; $second < self::SECONDS_TO_WAIT_FOR_WORKER; $second++) {
            Sleep::for(1)->second();

            if (Cache::pull($cacheKey)) {
                return null;
            }
        }

        return 'No worker did a job within '.self::SECONDS_TO_WAIT_FOR_WORKER.' seconds, so webhooks aren\'t sent. Keep "php artisan queue:work" running, as docs/deploy.md describes. If it is running, it may be busy: try again.';
    }

    private function scheduler(): ?string
    {
        // Redis answers with text.
        $ranAt = (int) Cache::get(self::SCHEDULER_RAN_AT);

        return $ranAt >= now()->subMinutes(self::MINUTES_WITHOUT_SCHEDULER)->getTimestamp()
            ? null
            : 'It hasn\'t run in the last '.self::MINUTES_WITHOUT_SCHEDULER.' minutes. Add the cron job from docs/deploy.md, which runs "php artisan schedule:run" every minute. If you just added it, wait a minute.';
    }

    private function email(): ?string
    {
        $from = config()->string('mail.from.address');

        if (str_ends_with($from, '@example.com')) {
            return "MAIL_FROM_ADDRESS is still {$from}. Set it in .env to an address your email service lets you send from.";
        }

        try {
            $transport = Mail::mailer()->getSymfonyTransport();

            if ($transport instanceof SmtpTransport) {
                $transport->start();
                $transport->stop();
            }
        } catch (Throwable $exception) {
            return rtrim("Can't connect to the email service. Check the MAIL_* settings in .env. {$this->withoutMailLogin($exception->getMessage())}");
        }

        return null;
    }

    /**
     * Some email services use a secret token as the username, and people share what this command says.
     */
    private function withoutMailLogin(string $message): string
    {
        $mailer = config('mail.mailers.'.config()->string('mail.default'));

        // A mistyped MAIL_URL can put the login anywhere in the message.
        if (filled($mailer['url'] ?? null)) {
            return '';
        }

        return str_replace(array_filter([$mailer['password'] ?? null, $mailer['username'] ?? null]), '[hidden]', $message);
    }

    private function storage(FileStore $files): ?string
    {
        foreach ([storage_path('logs'), storage_path('framework/views'), base_path('bootstrap/cache')] as $folder) {
            if (! is_writable($folder)) {
                return "Tarmac can't write to {$folder}. Give it to the user that runs PHP.";
            }
        }

        $file = 'doctor-'.Str::random();
        $works = $files->disk()->put($file, 'test') && $files->disk()->get($file) === 'test' && $files->disk()->delete($file);

        if (! $works) {
            return config('tarmac.attachment_disk') === 's3'
                ? 'Attachments can\'t be kept in S3. Check the AWS_* settings in .env, and that the key can read, write and delete.'
                : 'Attachments can\'t be kept in storage/app/private. Give storage/ to the user that runs PHP.';
        }

        return blank(config('passport.private_key')) && ! is_readable(Passport::keyPath('oauth-private.key'))
            ? 'The keys that sign chat apps in are missing. Run "php artisan passport:keys".'
            : null;
    }

    private function backups(Backups $backups): ?string
    {
        $problem = $backups->problem();

        if ($problem !== null) {
            return $problem;
        }

        $email = config('tarmac.backup_email');

        if ($email !== null && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return 'TARMAC_BACKUP_EMAIL in .env isn\'t an email address.';
        }

        if ($email !== null && ! config()->boolean('tarmac.sends_email')) {
            return 'Nobody hears about a failed backup, because nothing sends email. Set MAIL_MAILER in .env, or leave TARMAC_BACKUP_EMAIL empty.';
        }

        $newest = $backups->newest();

        return $newest === null || $backups->madeAt($newest)?->lt(now()->subHours(self::HOURS_WITHOUT_BACKUP))
            ? 'There is no backup from the last '.self::HOURS_WITHOUT_BACKUP.' hours. Run "php artisan tarmac:backup" to see why.'
            : null;
    }
}
