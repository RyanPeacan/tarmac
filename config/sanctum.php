<?php

declare(strict_types=1);

return [

    /*
    | No session guards: a browser that is signed in never works where a token is
    | needed.
    */

    'guard' => [],

    'stateful' => [],

    'routes' => false,

    /*
    | Each token has its own expiry.
    */

    'expiration' => null,

    /*
    | Lets people and secret scanners recognise a leaked token. Admin tokens have
    | their own prefix, in the AdminToken model.
    */

    'token_prefix' => 'tarmac_agent_',

];
