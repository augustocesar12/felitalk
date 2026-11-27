<?php

return [
    'infinitepay_new_operations_enabled' => (bool) env('INFINITEPAY_NEW_OPERATIONS_ENABLED', false),
    'pilot_organization_ids' => array_values(array_filter(array_map(
        'intval',
        explode(',', (string) env('MOBILE_PILOT_ORGANIZATION_IDS', '6')),
    ))),
    'infinite_tap_poc_organization_id' => (int) env('INFINITETAP_POC_ORGANIZATION_ID', 6),
];
