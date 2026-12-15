<?php

return [
    'disk' => env('ATTACHMENT_STORAGE_DISK', 'local'),
    'temporary_url_minutes' => 3,
    // Pilot only: comma-separated tenant IDs; disabled by default.
    'temporary_links' => [
        'organizations' => env('ATTACHMENT_TEMPORARY_LINK_ORGANIZATIONS', ''),
    ],
    'batch' => [
        'max_files' => (int) env('ATTACHMENT_BATCH_MAX_FILES', 10),
        'max_total_mb' => (int) env('ATTACHMENT_BATCH_MAX_TOTAL_MB', 100),
    ],

    // Preserve the existing limits by default. PHP/Nginx and the provider may
    // impose lower limits; raising these values alone does not change them.
    'max_mb' => [
        'image' => (int) env('ATTACHMENT_IMAGE_MAX_MB', 10),
        'document' => (int) env('ATTACHMENT_DOCUMENT_MAX_MB', 20),
        'audio' => (int) env('ATTACHMENT_AUDIO_MAX_MB', 20),
        'video' => (int) env('ATTACHMENT_VIDEO_MAX_MB', 30),
    ],
    'mime_extensions' => [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'application/pdf' => 'pdf',
        'application/xml' => 'xml',
        'application/json' => 'json',
        'text/json' => 'json',
        'text/xml' => 'xml',
        'text/csv' => 'csv',
        'application/pkix-cert' => 'cer',
        'application/zip' => 'zip',
        'application/vnd.rar' => 'rar',
        'application/msword' => 'doc',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.ms-excel' => 'xls',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
        'audio/mpeg' => 'mp3',
        'audio/ogg' => 'ogg',
        'audio/mp4' => 'm4a',
        'audio/x-m4a' => 'm4a',
        'video/mp4' => 'mp4',
        'video/webm' => 'webm',
    ],
];
