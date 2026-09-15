<?php

return [
    'readiness' => [
        'database' => (bool) env('HEALTH_DATABASE_REQUIRED', true),
        'cache' => (bool) env('HEALTH_CACHE_REQUIRED', true),
        'storage' => (bool) env('HEALTH_STORAGE_REQUIRED', true),
        'queue' => (bool) env(
            'HEALTH_QUEUE_REQUIRED',
            env('APP_ENV', 'production') === 'production'
        ),
        'scheduler' => (bool) env('HEALTH_SCHEDULER_REQUIRED', env('APP_ENV', 'production') === 'production'),
        'event_worker' => (bool) env('HEALTH_EVENT_WORKER_REQUIRED', env('APP_ENV', 'production') === 'production'),
        'realtime_worker' => (bool) env('HEALTH_REALTIME_WORKER_REQUIRED', false),
        'automation_worker' => (bool) env('HEALTH_AUTOMATION_WORKER_REQUIRED', env('APP_ENV', 'production') === 'production'),
        'background_worker' => (bool) env('HEALTH_BACKGROUND_WORKER_REQUIRED', false),
        'payment_worker' => (bool) env('HEALTH_PAYMENT_WORKER_REQUIRED', false),
        'transcription_worker' => (bool) env('HEALTH_TRANSCRIPTION_WORKER_REQUIRED', false),
        'reverb' => (bool) env('HEALTH_REVERB_REQUIRED', false),
    ],
    'heartbeat_ttl_minutes' => (int) env('HEALTH_HEARTBEAT_TTL_MINUTES', 5),
];
