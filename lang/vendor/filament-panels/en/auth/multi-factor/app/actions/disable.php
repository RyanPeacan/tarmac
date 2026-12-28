<?php

declare(strict_types=1);

// Two-factor login is required, so turning the app off only ever leads to setting up another.
return [

    'label' => 'Replace',

    'modal' => [

        'heading' => 'Replace authenticator app',

        'description' => 'Confirm with your current app. It stops working, and you set up the new one straight away.',

        'actions' => [

            'submit' => [
                'label' => 'Continue',
            ],

        ],

    ],

    'notifications' => [

        'disabled' => [
            'title' => 'Now set up your new authenticator app',
        ],

    ],

];
