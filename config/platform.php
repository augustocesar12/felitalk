<?php

return [
    // Hard deletion is intended only for controlled cleanup of test tenants.
    'tenant_deletion_enabled' => (bool) env('PLATFORM_TENANT_DELETION_ENABLED', false),
];
