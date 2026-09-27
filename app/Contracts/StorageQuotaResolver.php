<?php

namespace App\Contracts;

use App\Models\Organization;

interface StorageQuotaResolver
{
    public function quotaBytes(Organization $organization): int;
}
