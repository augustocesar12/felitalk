<?php

return [
    'automation' => [
        'max_chained_actions' => (int) env('AUTOMATION_MAX_CHAINED_ACTIONS', 10),
    ],
    'queues' => [
        'messages' => env('QUEUE_MESSAGES', 'messages'),
        'events' => env('QUEUE_EVENTS', 'events'),
        'webhooks' => env('QUEUE_WEBHOOKS', 'webhooks'),
        'automation' => env('QUEUE_AUTOMATION', 'automations'),
        'ai' => env('QUEUE_AI', 'ai'),
        'media' => env('QUEUE_MEDIA', 'media'),
        'notifications' => env('QUEUE_NOTIFICATIONS', 'notifications'),
        'payments' => env('QUEUE_PAYMENTS', 'payments'),
    ],
];
