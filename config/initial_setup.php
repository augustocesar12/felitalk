<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Initial Super Admin
    |--------------------------------------------------------------------------
    |
    | These values are read from the environment here, instead of inside the
    | seeder, so the initial setup also works when Laravel's config is cached.
    |
    */
    'super_admin' => [
        'name' => env('STARTER_ADMIN_NAME'),
        'email' => env('STARTER_ADMIN_EMAIL'),
        'password' => env('STARTER_ADMIN_PASSWORD'),
        'phone' => env('STARTER_ADMIN_PHONE'),
    ],
];
