<?php

declare(strict_types=1);

return [

    /*
    | Where a chat app may send people back to after they approve it: Claude,
    | ChatGPT, or an app on their own computer. No other app can register.
    */

    'redirect_domains' => [
        'https://claude.ai',
        'https://claude.com',
        'https://chatgpt.com',
        'http://localhost',
    ],

];
