<?php

return [
    'scheduling_push_enabled' => (bool) env('SCHEDULING_PUSH_ENABLED', false),
    'scheduling_reminders_enabled' => (bool) env('SCHEDULING_WHATSAPP_REMINDERS_ENABLED', false),
    'scheduling_notification_organizations' => array_values(array_filter(array_map('intval', explode(',', (string) env('SCHEDULING_NOTIFICATION_ORGANIZATION_IDS', ''))))),
    'fcm_service_account_path' => env('FCM_SERVICE_ACCOUNT_PATH'),
    'infinitepay_new_operations_enabled' => (bool) env('INFINITEPAY_NEW_OPERATIONS_ENABLED', false),
    'pilot_organization_ids' => array_values(array_filter(array_map(
        'intval',
        explode(',', (string) env('MOBILE_PILOT_ORGANIZATION_IDS', '6')),
    ))),
    'infinite_tap_poc_organization_id' => (int) env('INFINITETAP_POC_ORGANIZATION_ID', 6),
];
