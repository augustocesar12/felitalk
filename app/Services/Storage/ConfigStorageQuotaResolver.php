<?php

namespace App\Services\Storage;

use App\Contracts\StorageQuotaResolver;
use App\Models\Organization;

class ConfigStorageQuotaResolver implements StorageQuotaResolver
{
    public function quotaBytes(Organization $organization): int
    {
        $gigabytes = max(0, (int) config('storage_quota.default_gb', 25));

        return $gigabytes > intdiv(PHP_INT_MAX, 1_073_741_824)
            ? PHP_INT_MAX
            : $gigabytes * 1_073_741_824;
    }
}
