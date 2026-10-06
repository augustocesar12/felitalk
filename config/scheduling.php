<?php

return [
    'base_url' => env('ERPRO_SCHEDULING_URL', env('ERPRO_LICENSING_URL')),
    'connect_timeout' => (int) env('ERPRO_SCHEDULING_CONNECT_TIMEOUT', 3),
    'timeout' => (int) env('ERPRO_SCHEDULING_TIMEOUT', 8),
];
