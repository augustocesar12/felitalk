<?php

return [
    'restrict_pilot_phone' => (bool) env('GUIDED_SCHEDULING_RESTRICT_PILOT_PHONE', false),
    'pilot_organization_id' => (int) env('GUIDED_SCHEDULING_PILOT_ORGANIZATION_ID', 6),
    'pilot_phone' => (string) env('GUIDED_SCHEDULING_PILOT_PHONE', '5517997461609'),
];
