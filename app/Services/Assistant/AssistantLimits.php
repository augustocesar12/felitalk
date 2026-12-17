<?php

namespace App\Services\Assistant;

use App\Models\Organization;
use App\Services\Billing\CommercialEntitlementService;

final class AssistantLimits
{
    // A commercial entitlement can reduce the pilot ceiling, never increase it.
    public function limit(int $organizationId, string $key, string $configKey): int
    {
        $ceiling = max(0, (int) config('assistant.'.$configKey, 0));
        $license = Organization::query()->find($organizationId)?->license()->first();
        if (! $license) {
            return 0;
        }
        $limit = app(CommercialEntitlementService::class)->limit($license, $key);

        return isset($limit['effective']) ? min($ceiling, (int) $limit['effective']) : $ceiling;
    }
}
