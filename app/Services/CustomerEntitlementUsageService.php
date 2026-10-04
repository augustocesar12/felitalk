<?php

namespace App\Services;

use App\Models\Organization;
use App\Models\OrganizationLicense;
use App\Services\Billing\CommercialEntitlementService;

final readonly class CustomerEntitlementUsageService
{
    public function __construct(
        private CustomerUsageMetricsService $metrics,
        private CommercialEntitlementService $commercial,
    ) {}

    /** @return array<string, mixed> */
    public function for(Organization $organization): array
    {
        $organization->loadMissing('license');
        $license = $organization->license;
        $usableLicense = $license && $this->hasUsableSnapshot($license) ? $license : null;
        $current = $this->metrics->currentUsage((int) $organization->id);
        $storage = $this->metrics->storage((int) $organization->id);

        return [
            'plan' => $usableLicense ? $this->commercial->plan($usableLicense) : null,
            'schema_version' => $license ? $this->commercial->schemaVersion($license) : null,
            'stale' => $license ? $this->isStale($license) : false,
            'entitlements' => $usableLicense ? $this->commercial->entitlements($usableLicense) : [],
            'limits' => [
                'agents' => $this->compose('agents', (int) $current['users']['used'], $usableLicense),
                'departments' => $this->compose('departments', (int) $current['departments']['used'], $usableLicense),
                'channels' => $this->compose('channels', (int) $current['channels']['used'], $usableLicense, [
                    'connected' => (int) $current['channels']['connected'],
                    'attention' => (int) $current['channels']['attention'],
                ]),
                'storage' => $this->compose('storage', (int) $storage['occupied_bytes'], $usableLicense),
            ],
        ];
    }

    /** @param array<string, int> $details */
    private function compose(string $key, int $used, ?OrganizationLicense $license, array $details = []): array
    {
        $limit = $license ? $this->commercial->limit($license, $key) : null;
        $effective = $limit['effective'] ?? null;
        $unlimited = ($limit['unlimited'] ?? false) === true;

        return [
            'key' => $key,
            'used' => max(0, $used),
            'limit' => $effective,
            'unit' => $limit['unit'] ?? null,
            'unlimited' => $unlimited,
            'percentage' => $unlimited || $limit === null ? null : $this->percentage(max(0, $used), $effective),
            'source' => $limit['source'] ?? null,
            'details' => $details,
        ];
    }

    private function percentage(int $used, ?int $limit): int
    {
        if ($limit === null) {
            return 0;
        }
        if ($limit === 0) {
            return $used === 0 ? 0 : 100;
        }
        if ($used >= $limit) {
            return 100;
        }

        return min(100, (int) round(($used / $limit) * 100));
    }

    private function isStale(OrganizationLicense $license): bool
    {
        return data_get($license->snapshot, 'valid') === true
            && $license->valid_until?->isFuture()
            && $license->last_failed_at !== null
            && ($license->last_validated_at === null || $license->last_failed_at->isAfter($license->last_validated_at));
    }

    private function hasUsableSnapshot(OrganizationLicense $license): bool
    {
        return data_get($license->snapshot, 'valid') === true
            && $license->valid_until?->isFuture();
    }
}
