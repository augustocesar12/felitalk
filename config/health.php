<?php

return [
    'required_queue_connection' => env('HEALTH_REQUIRED_QUEUE_CONNECTION', in_array(env('APP_ENV', 'production'), ['production', 'staging'], true) ? 'rabbitmq' : null),
    'messaging' => [
        'failed_events_threshold' => (int) env('HEALTH_FAILED_EVENTS_THRESHOLD', 1),
        'blocked_events_threshold' => (int) env('HEALTH_BLOCKED_EVENTS_THRESHOLD', 1),
        'uncertain_messages_threshold' => (int) env('HEALTH_UNCERTAIN_MESSAGES_THRESHOLD', 1),
        'stale_messages_threshold' => (int) env('HEALTH_STALE_MESSAGES_THRESHOLD', 1),
        'stale_message_minutes' => (int) env('HEALTH_STALE_MESSAGE_MINUTES', 15),
    ],
    'readiness' => [
        'database' => (bool) env('HEALTH_DATABASE_REQUIRED', true),
        'cache' => (bool) env('HEALTH_CACHE_REQUIRED', true),
        'storage' => (bool) env('HEALTH_STORAGE_REQUIRED', true),
        'queue' => (bool) env('HEALTH_QUEUE_REQUIRED', in_array(env('APP_ENV', 'production'), ['production', 'staging'], true)),
        'event_queue' => (bool) env('HEALTH_EVENT_QUEUE_REQUIRED', in_array(env('APP_ENV', 'production'), ['production', 'staging'], true) && env('EVENT_ENGINE_ENABLED', true)),
        'scheduler' => (bool) env('HEALTH_SCHEDULER_REQUIRED', in_array(env('APP_ENV', 'production'), ['production', 'staging'], true)),
        'event_worker' => (bool) env('HEALTH_EVENT_WORKER_REQUIRED', in_array(env('APP_ENV', 'production'), ['production', 'staging'], true) && env('EVENT_ENGINE_ENABLED', true)),
        'realtime_worker' => (bool) env('HEALTH_REALTIME_WORKER_REQUIRED', false),
        'automation_worker' => (bool) env('HEALTH_AUTOMATION_WORKER_REQUIRED', in_array(env('APP_ENV', 'production'), ['production', 'staging'], true) && env('EVENT_ENGINE_ENABLED', true)),
        'background_worker' => (bool) env('HEALTH_BACKGROUND_WORKER_REQUIRED', in_array(env('APP_ENV', 'production'), ['production', 'staging'], true)),
        'payment_worker' => (bool) env('HEALTH_PAYMENT_WORKER_REQUIRED', in_array(env('APP_ENV', 'production'), ['production', 'staging'], true)),
        'transcription_worker' => (bool) env('HEALTH_TRANSCRIPTION_WORKER_REQUIRED', env('OPENAI_TRANSCRIPTION_ENABLED', false)),
        'reverb' => (bool) env('HEALTH_REVERB_REQUIRED', false),
    ],
    'heartbeat_ttl_minutes' => (int) env('HEALTH_HEARTBEAT_TTL_MINUTES', 5),
];
