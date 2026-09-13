<?php

return [
    'enabled' => env('EVENT_ENGINE_ENABLED', true),
    'connection' => env('EVENT_ENGINE_CONNECTION', 'database'),
    'queue' => 'events',
    // Explicit administrative allowlist. No arbitrary URLs supplied by clients.
    'webhook_hosts' => array_filter(explode(',', env('AUTOMATION_WEBHOOK_HOSTS', ''))),
    'erpro_url' => env('ERPRO_LICENSING_URL'),
    'license_cache_minutes' => 15,
    'license_grace_hours' => 24,
    'module_map' => [], // Local feature => ERPro module slug; identical slugs by default.
];
