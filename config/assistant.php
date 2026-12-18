<?php

return [
    'enabled' => (bool) env('ASSISTANT_ENABLED', false),
    'ingress_diagnostics' => (bool) env('ASSISTANT_INGRESS_DIAGNOSTICS', false),
    'ai_model' => env('ASSISTANT_AI_MODEL', 'gpt-6-luna'),
    'processing_enabled' => (bool) env('ASSISTANT_PROCESSING_ENABLED', false),
    'dedicated_enabled' => (bool) env('ASSISTANT_DEDICATED_ENABLED', false),
    'auto_post_enabled' => (bool) env('ASSISTANT_AUTO_POST_ENABLED', false),
    'media_enabled' => (bool) env('ASSISTANT_MEDIA_ENABLED', false),
    'allowed_organizations' => array_values(array_filter(array_map('intval', explode(',', (string) env('ASSISTANT_ALLOWED_ORGANIZATIONS', ''))))),
    'webhook_base_url' => env('ASSISTANT_WEBHOOK_BASE_URL', env('APP_URL')),
    'max_groups' => 1,
    'max_users' => 20,
    'max_daily_messages' => 200,
    'max_media_bytes' => 5 * 1024 * 1024,
    'selection_minutes' => 30,
    'minimum_confidence' => 0.95,
    'scan_binary' => env('ASSISTANT_SCAN_BINARY', '/usr/bin/clamdscan'),
];
