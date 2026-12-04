<?php

return [
    'enabled' => (bool) env('MESSAGE_GOVERNOR_ENABLED', false),
    'shadow_enabled' => (bool) env('MESSAGE_GOVERNOR_SHADOW_ENABLED', false),
    'human_precedence' => [
        'enabled' => (bool) env('MESSAGE_HUMAN_PRECEDENCE_ENABLED', false),
    ],
    'cooldown' => [
        'enabled' => (bool) env('MESSAGE_COOLDOWN_ENABLED', false),
        'windows' => [
            // Preserves the existing six-hour auto-reply default. The producer
            // can provide the already-supported per-instance override.
            'auto_reply' => 21600,
        ],
    ],
    'anti_loop' => [
        // Independent ceiling: off by default, then shadow, then enforce.
        'mode' => env('MESSAGE_ANTI_LOOP_MODE', 'off'),
    ],
    'retry' => [
        'max_attempts' => (int) env('MESSAGE_GOVERNOR_RETRY_MAX_ATTEMPTS', 2),
        'delays_seconds' => array_map(
            'intval',
            explode(',', (string) env('MESSAGE_GOVERNOR_RETRY_DELAYS_SECONDS', '60,300')),
        ),
    ],
    'deduplication' => [
        'contextual_window_seconds' => 120,
        'windows' => [
            'bot' => [
                'conversation' => 120,
                'greeting' => 300,
                'status' => 60,
                'notification' => 60,
            ],
            'automation' => [
                'conversation' => 60,
                'greeting' => 300,
                'status' => 60,
                'notification' => 60,
            ],
            // System messages are opt-in by purpose. Routing/transfer,
            // transactional, payment and administrative notices stay exempt.
            'system' => [
                'greeting' => 300,
            ],
        ],
    ],
];
