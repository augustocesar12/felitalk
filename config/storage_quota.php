<?php

return [
    'enabled' => (bool) env('STORAGE_QUOTA_ENABLED', false),
    'default_gb' => max(0, (int) env('STORAGE_DEFAULT_QUOTA_GB', 25)),
];
