<?php

declare(strict_types=1);

return [

    /*
    | IP addresses or ranges of the reverse proxies in front of Tarmac, separated
    | by commas. Their X-Forwarded-* headers are believed; nobody else's are.
    */

    'trusted_proxies' => (string) env('TARMAC_TRUSTED_PROXIES', ''),

];
