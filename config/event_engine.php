<?php

return [
    'provisioning_replay_seconds' => (int) env('ERPRO_PROVISIONING_REPLAY_SECONDS', 300),
    'erpro_provisioning_public_key' => env('ERPRO_PROVISIONING_PUBLIC_KEY'),
    'erpro_provisioning_public_key_path' => env('ERPRO_PROVISIONING_PUBLIC_KEY_PATH'),
    'enabled' => env('EVENT_ENGINE_ENABLED', true),
    'connection' => env('EVENT_ENGINE_CONNECTION', 'database'),
    'queue' => 'events',
    // Explicit administrative allowlist. No arbitrary URLs supplied by clients.
    'webhook_hosts' => array_filter(explode(',', env('AUTOMATION_WEBHOOK_HOSTS', ''))),
    // Opt-in exact destination and SHA-256 of the central n8n bearer.
    'shared_guided_webhook_url' => env('FELITALK_SHARED_GUIDED_WEBHOOK_URL'),
    'shared_guided_bearer_hash' => env('FELITALK_SHARED_GUIDED_BEARER_HASH'),
    'replay_window_seconds' => (int) env('AUTOMATION_REPLAY_WINDOW_SECONDS', 300),
    'delivery_max_attempts' => (int) env('AUTOMATION_DELIVERY_MAX_ATTEMPTS', 6),
    'erpro_url' => env('ERPRO_LICENSING_URL'),
    'erpro_app_slug' => env('ERPRO_APP_SLUG', 'felitalk'),
    'erpro_saas_client_id' => env('ERPRO_SAAS_CLIENT_ID'),
    'erpro_saas_client_secret' => env('ERPRO_SAAS_CLIENT_SECRET'),
    'erpro_webhook_secret' => env('ERPRO_LICENSING_WEBHOOK_SECRET'),
    'erpro_webhook_replay_seconds' => (int) env('ERPRO_LICENSING_WEBHOOK_REPLAY_SECONDS', 300),
    'license_cache_minutes' => 15,
    'license_grace_hours' => 24,
    'license_refresh_lock_seconds' => 30,
    'license_refresh_queue_ttl_seconds' => 60,
    'module_map' => [
        'whatsapp_meta' => 'whatsapp-meta',
        'audio_transcription' => 'audio-transcription',
    ], // Local feature => ERPro module slug; canonical local keys remain accepted.
];
