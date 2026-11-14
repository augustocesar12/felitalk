<?php

return [
    'pilot_organization_ids' => array_values(array_filter(array_map(
        'intval',
        explode(',', (string) env('MOBILE_PILOT_ORGANIZATION_IDS', '6')),
    ))),
];
