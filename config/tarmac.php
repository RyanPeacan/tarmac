<?php

declare(strict_types=1);

return [

    /*
    | The letters in front of a card's number, such as TAR in TAR-42.
    */

    'card_prefix' => (string) env('TARMAC_CARD_PREFIX', 'TAR'),

    /*
    | How long an agent keeps a card it claimed without doing anything on it.
    */

    'claim_minutes' => max(1, (int) env('TARMAC_CLAIM_MINUTES') ?: 120),

    /*
    | How many calls each token can make in a minute, to /mcp or /mcp/admin.
    */

    'mcp_calls_per_minute' => max(1, (int) env('TARMAC_MCP_CALLS_PER_MINUTE') ?: 120),

    /*
    | Whether agents with an admin token can manage members, lists and webhooks at
    | /mcp/admin. While it is off, that address doesn't exist.
    */

    'admin_mcp' => filter_var(env('TARMAC_ADMIN_MCP'), FILTER_VALIDATE_BOOL),

    /*
    | Whether webhooks can go to private and local network addresses. Anyone who can
    | set up a webhook could then make this server call others on its network.
    */

    'allow_private_webhooks' => filter_var(env('TARMAC_ALLOW_PRIVATE_WEBHOOKS'), FILTER_VALIDATE_BOOL),

    /*
    | How many webhook deliveries one card can cause in 24 hours. After that, its
    | webhooks are paused until an admin resumes them, so agents can't wake each
    | other forever.
    */

    'card_webhook_limit' => max(1, (int) env('TARMAC_CARD_WEBHOOK_LIMIT') ?: 50),

    /*
    | Names and repos of projects that sync_projects must leave out. An asterisk
    | stands for any text, as in github.com/example/*.
    */

    'sync_ignore' => array_values(array_filter(array_map(trim(...), explode(',', (string) env('TARMAC_SYNC_IGNORE'))))),

    /*
    | The disk in config/filesystems.php that keeps attachments: "local", which is
    | storage/app/private on this server, or "s3". It has to be private.
    */

    'attachment_disk' => env('TARMAC_ATTACHMENT_DISK') ?: 'local',

    /*
    | How large an attachment can be. PHP's post_max_size and the web server have
    | limits of their own, which must be at least as high.
    */

    'attachment_max_mb' => max(1, (int) env('TARMAC_ATTACHMENT_MAX_MB') ?: 25),

    /*
    | How much all attachments together can take up, with those of cards in the
    | trash. It keeps one agent from filling the disk.
    */
    'attachment_total_mb' => max(1, (int) env('TARMAC_ATTACHMENT_TOTAL_MB') ?: 5120),

    /*
    | The disk that nightly backups go to: "local", which is storage/app/private/backups
    | on this server, or "s3". Null turns them off. The rest is in config/backup.php.
    */

    'backup_disk' => env('TARMAC_BACKUP_DISK') ?: null,

    /*
    | Who gets an email when a backup fails.
    */

    'backup_email' => env('TARMAC_BACKUP_EMAIL') ?: null,

    /*
    | IP addresses or ranges of the reverse proxies in front of Tarmac, separated
    | by commas. Their X-Forwarded-* headers are believed; nobody else's are.
    */

    'trusted_proxies' => (string) env('TARMAC_TRUSTED_PROXIES', ''),

    /*
    | Whether MAIL_MAILER points at something that delivers email. When it doesn't,
    | admins copy invite links by hand and people can't reset their own password.
    */

    'sends_email' => ! in_array(env('MAIL_MAILER', 'log'), ['log', 'array'], true),

];
