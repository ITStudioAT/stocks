<?php

return [

    'name' => 'GKStocks',
    'version' => '2.0.11',

    'protected_admin' => [
        'email' => env('SUPER_ADMIN_EMAIL'),
        'first_name' => env('SUPER_ADMIN_FIRST_NAME', 'Protected'),
        'last_name' => env('SUPER_ADMIN_LAST_NAME', 'Administrator'),
    ],
];
