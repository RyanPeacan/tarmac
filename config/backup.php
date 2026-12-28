<?php

declare(strict_types=1);

use Spatie\Backup\Notifications\Notifiable;
use Spatie\Backup\Notifications\Notifications\BackupHasFailedNotification;
use Spatie\Backup\Notifications\Notifications\BackupWasSuccessfulNotification;
use Spatie\Backup\Notifications\Notifications\CleanupHasFailedNotification;
use Spatie\Backup\Notifications\Notifications\CleanupWasSuccessfulNotification;
use Spatie\Backup\Notifications\Notifications\HealthyBackupWasFoundNotification;
use Spatie\Backup\Notifications\Notifications\UnhealthyBackupWasFoundNotification;
use Spatie\Backup\Tasks\Cleanup\Strategies\DefaultStrategy;

$disk = env('TARMAC_BACKUP_DISK') ?: 'local';
$days = max(1, (int) env('TARMAC_BACKUP_DAYS') ?: 14);
$keepsAttachmentsHere = (env('TARMAC_ATTACHMENT_DISK') ?: 'local') === 'local';

// The package refuses to start with an address that isn't one. "tarmac:doctor" reports it instead.
$email = filter_var(env('TARMAC_BACKUP_EMAIL'), FILTER_VALIDATE_EMAIL);
$onFailure = $email === false ? [] : ['mail'];

return [

    /*
    | Settings of spatie/laravel-backup, which makes the archives. Set the TARMAC_BACKUP_*
    | variables instead of changing this file, and make backups with "php artisan
    | tarmac:backup", which keeps others from reading the database meanwhile.
    */

    'backup' => [
        'name' => 'backups',

        'source' => [
            'files' => [
                'include' => $keepsAttachmentsHere ? [storage_path('app/private/attachments')] : [],
                'exclude' => [],
                'follow_links' => false,
                'ignore_unreadable_directories' => false,
                'relative_path' => storage_path('app/private'),
            ],

            'databases' => [env('DB_CONNECTION', 'sqlite')],
        ],

        'database_dump_compressor' => null,
        'database_dump_file_timestamp_format' => null,
        'database_dump_filename_base' => 'database',
        'database_dump_file_extension' => '',

        'destination' => [
            'compression_method' => ZipArchive::CM_DEFAULT,
            'compression_level' => 9,
            'filename_prefix' => '',
            'disks' => [$disk],
            'continue_on_failure' => false,
        ],

        'temporary_directory' => storage_path('app/backup-temp'),
        'password' => env('TARMAC_BACKUP_PASSWORD') ?: null,
        'encryption' => 'aes256',
        'verify_backup' => true,
        // An attachment that is deleted while it is being copied stops the first one.
        'tries' => 2,
        'retry_delay' => 0,
    ],

    'notifications' => [
        'notifications' => [
            BackupHasFailedNotification::class => $onFailure,
            CleanupHasFailedNotification::class => $onFailure,
            UnhealthyBackupWasFoundNotification::class => $onFailure,
            BackupWasSuccessfulNotification::class => [],
            CleanupWasSuccessfulNotification::class => [],
            HealthyBackupWasFoundNotification::class => [],
        ],

        'notifiable' => Notifiable::class,

        'mail' => [
            'to' => $email ?: 'nobody@example.com',
            'from' => [
                'address' => env('MAIL_FROM_ADDRESS', 'hello@example.com'),
                'name' => env('MAIL_FROM_NAME', 'Tarmac'),
            ],
        ],

        'slack' => ['webhook_url' => '', 'channel' => null, 'username' => null, 'icon' => null],
    ],

    'log_channel' => null,

    'monitor_backups' => [
        [
            'name' => 'backups',
            'disks' => [$disk],
            'health_checks' => [],
        ],
    ],

    'cleanup' => [
        'strategy' => DefaultStrategy::class,

        'default_strategy' => [
            'keep_all_backups_for_days' => $days,
            'keep_daily_backups_for_days' => 0,
            'keep_weekly_backups_for_weeks' => 0,
            'keep_monthly_backups_for_months' => 0,
            'keep_yearly_backups_for_years' => 0,
            'delete_oldest_backups_when_using_more_megabytes_than' => null,
        ],

        'tries' => 1,
        'retry_delay' => 0,
    ],

];
