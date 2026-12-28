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
    | How many calls to /mcp each token can make in a minute.
    */

    'mcp_calls_per_minute' => max(1, (int) env('TARMAC_MCP_CALLS_PER_MINUTE') ?: 120),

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
