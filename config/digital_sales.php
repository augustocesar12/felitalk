<?php

return [
    'buyer_password_organizations' => env('DIGITAL_BUYER_PASSWORD_ORGANIZATIONS', ''),
    'disk' => env('DIGITAL_SALES_DISK', 'r2'),
    'max_pdf_kilobytes' => (int) env('DIGITAL_SALES_MAX_PDF_KB', 51200),
    'portal_session_minutes' => (int) env('DIGITAL_SALES_SESSION_MINUTES', 720),
    'watermark_python' => env('DIGITAL_SALES_WATERMARK_PYTHON', 'python3'),
    'watermark_cache_mb' => (int) env('DIGITAL_SALES_WATERMARK_CACHE_MB', 512),
    'watermark_cache_minutes' => (int) env('DIGITAL_SALES_WATERMARK_CACHE_MINUTES', 1440),
    'watermark_parallelism' => (int) env('DIGITAL_SALES_WATERMARK_PARALLELISM', 2),
    'watermark_async' => (bool) env('DIGITAL_SALES_WATERMARK_ASYNC', false),
    'watermark_queue' => env('DIGITAL_SALES_WATERMARK_QUEUE', 'digital-pdf'),
    'watermark_timeout' => (int) env('DIGITAL_SALES_WATERMARK_TIMEOUT', 45),
    'download_link_minutes' => (int) env('DIGITAL_SALES_LINK_MINUTES', 30),
];
