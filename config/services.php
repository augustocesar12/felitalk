<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'evolution_go' => [
        'webhook_secret' => env('EVOLUTION_WEBHOOK_SECRET'),
        'base_url' => env('EVOLUTION_GO_BASE_URL'),
        'global_api_key' => env('EVOLUTION_GO_GLOBAL_API_KEY'),
        'timeout' => (int) env('EVOLUTION_GO_TIMEOUT', 30),
        'connect_timeout' => (int) env('EVOLUTION_GO_CONNECT_TIMEOUT', 10),
        'challenge_ttl_seconds' => (int) env('EVOLUTION_GO_CHALLENGE_TTL_SECONDS', 300),
        'challenge_initial_delay_ms' => (int) env('EVOLUTION_GO_CHALLENGE_INITIAL_DELAY_MS', 1000),
        'challenge_retry_attempts' => (int) env('EVOLUTION_GO_CHALLENGE_RETRY_ATTEMPTS', 2),
        'challenge_retry_delay_ms' => (int) env('EVOLUTION_GO_CHALLENGE_RETRY_DELAY_MS', 1000),
        'default_country_code' => env('WHATSAPP_DEFAULT_COUNTRY_CODE', '55'),
        'local_number_lengths' => array_map('intval', explode(',', env('WHATSAPP_LOCAL_NUMBER_LENGTHS', '10,11'))),
        'phone_min_digits' => (int) env('WHATSAPP_PHONE_MIN_DIGITS', 12),
        'phone_max_digits' => (int) env('WHATSAPP_PHONE_MAX_DIGITS', 15),
    ],

    'brevo' => [
        'api_key' => env('BREVO_API_KEY'),
        'smtp_host' => env('BREVO_SMTP_HOST', 'smtp-relay.brevo.com'),
        'smtp_port' => env('BREVO_SMTP_PORT', 587),
        'smtp_scheme' => env('BREVO_SMTP_SCHEME', 'smtp'),
        'api_url' => env('BREVO_API_URL', 'https://api.brevo.com/v3/smtp/email'),
        'from_address' => env('BREVO_FROM_ADDRESS', env('MAIL_FROM_ADDRESS')),
        'from_name' => env('BREVO_FROM_NAME', env('MAIL_FROM_NAME', env('APP_NAME'))),
    ],

    'openai' => [
        'enabled' => env('OPENAI_ENABLED', false),
        'api_key' => env('OPENAI_API_KEY'),
        'base_url' => env('OPENAI_BASE_URL', 'https://api.openai.com/v1'),
        'model' => env('OPENAI_MODEL', 'gpt-5-nano'),
        'sales_analysis_enabled' => env('OPENAI_SALES_ANALYSIS_ENABLED', true),
        'sales_analysis_model' => env('OPENAI_SALES_ANALYSIS_MODEL', env('OPENAI_MODEL', 'gpt-5-nano')),
        'ocr_enabled' => env('OPENAI_OCR_ENABLED', false),
        'ocr_model' => env('OPENAI_OCR_MODEL', env('OPENAI_MODEL', 'gpt-4.1-mini')),
        'ocr_max_file_size' => (int) env('OPENAI_OCR_MAX_FILE_SIZE', 15 * 1024 * 1024),
        'transcription_enabled' => env('OPENAI_TRANSCRIPTION_ENABLED', false),
        'transcription_automatic' => env('OPENAI_TRANSCRIPTION_AUTOMATIC', false),
        'transcription_queue' => env('OPENAI_TRANSCRIPTION_QUEUE', 'transcriptions'),
        'transcription_model' => env('OPENAI_TRANSCRIPTION_MODEL', 'gpt-4o-mini-transcribe'),
        'transcription_language' => env('OPENAI_TRANSCRIPTION_LANGUAGE', 'pt'),
        'transcription_prompt' => env('OPENAI_TRANSCRIPTION_PROMPT', 'Atendimento escolar em portugues do Brasil. Podem aparecer nomes de alunos, responsaveis, turmas, matriculas, departamentos e pagamentos.'),
        'transcription_max_file_size' => (int) env('OPENAI_TRANSCRIPTION_MAX_FILE_SIZE', 20 * 1024 * 1024),
        'transcription_timeout' => (int) env('OPENAI_TRANSCRIPTION_TIMEOUT', 120),
        'transcription_stale_after_minutes' => (int) env('OPENAI_TRANSCRIPTION_STALE_AFTER_MINUTES', 5),
        'timeout' => (int) env('OPENAI_TIMEOUT', 20),
    ],

    'abacatepay' => [
        'base_url' => env('ABACATEPAY_BASE_URL', 'https://api.abacatepay.com/v2'),
    ],

    'payments' => [
        'default_provider' => env('PAYMENT_DEFAULT_PROVIDER', 'asaas'),
    ],

    'brasil_api' => [
        'base_url' => env('BRASIL_API_BASE_URL', 'https://brasilapi.com.br/api'),
        'connect_timeout' => (int) env('BRASIL_API_CONNECT_TIMEOUT', 3),
        'timeout' => (int) env('BRASIL_API_TIMEOUT', 8),
        'cnpj_cache_hours' => (int) env('BRASIL_API_CNPJ_CACHE_HOURS', 24),
    ],

    'asaas' => [
        'base_url' => env('ASAAS_BASE_URL', 'https://api.asaas.com/v3'),
        'sandbox_base_url' => env('ASAAS_SANDBOX_BASE_URL', 'https://api-sandbox.asaas.com/v3'),
    ],

    'pagbank' => [
        'base_url' => env('PAGBANK_BASE_URL', 'https://api.pagseguro.com'),
        'sandbox_base_url' => env('PAGBANK_SANDBOX_BASE_URL', 'https://sandbox.api.pagseguro.com'),
        'sdk_url' => env('PAGBANK_SDK_URL', 'https://assets.pagseguro.com.br/checkout-sdk-js/rc/dist/browser/pagseguro.min.js'),
        'connect_redirect_uri' => env('PAGBANK_CONNECT_REDIRECT_URI'),
        'connect' => [
            'sandbox' => [
                'client_id' => env('PAGBANK_CONNECT_SANDBOX_CLIENT_ID'),
                'client_secret' => env('PAGBANK_CONNECT_SANDBOX_CLIENT_SECRET'),
                'platform_token' => env('PAGBANK_CONNECT_SANDBOX_PLATFORM_TOKEN'),
                'authorize_url' => env('PAGBANK_CONNECT_SANDBOX_AUTHORIZE_URL', 'https://connect.sandbox.pagbank.com.br/oauth2/authorize'),
            ],
            'production' => [
                'client_id' => env('PAGBANK_CONNECT_PRODUCTION_CLIENT_ID'),
                'client_secret' => env('PAGBANK_CONNECT_PRODUCTION_CLIENT_SECRET'),
                'platform_token' => env('PAGBANK_CONNECT_PRODUCTION_PLATFORM_TOKEN'),
                'authorize_url' => env('PAGBANK_CONNECT_PRODUCTION_AUTHORIZE_URL', 'https://connect.pagbank.com.br/oauth2/authorize'),
            ],
        ],
    ],

];
