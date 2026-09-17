<?php

return [
    'enabled' => (bool) env('FELIMEET_ENABLED', false),
    'base_url' => env('FELIMEET_BASE_URL'),
    'client_id' => env('FELIMEET_CLIENT_ID'),
    'client_secret' => env('FELIMEET_CLIENT_SECRET'),
    'timeout' => (int) env('FELIMEET_TIMEOUT', 5),
    'connect_timeout' => (int) env('FELIMEET_CONNECT_TIMEOUT', 2),
    'webhook_secret' => env('FELIMEET_WEBHOOK_SECRET'),
    'webhook_tolerance' => (int) env('FELIMEET_WEBHOOK_TOLERANCE', 300),
];
