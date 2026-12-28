<?php

declare(strict_types=1);

return [

    /*
    | The letters in front of a card's number, such as TAR in TAR-42.
    */

    'card_prefix' => (string) env('TARMAC_CARD_PREFIX', 'TAR'),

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
