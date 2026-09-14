<?php

namespace App\Services\Features;

use App\Models\Organization;
use App\Services\Billing\PlanFeatureService;

final readonly class EntitlementService
{
    public function __construct(private PlanFeatureService $legacyEntitlements) {}

    public function allows(Organization $organization, string $capability): bool
    {
        $entitlements = ($organization->settings ?? [])['feature_entitlements'] ?? [];

        if (array_key_exists($capability, $entitlements) && is_bool($entitlements[$capability])) {
            return $entitlements[$capability];
        }

        $legacyKey = config("features.catalog.{$capability}.legacy_key", $capability);

        return $this->legacyEntitlements->organizationHasFeature($organization, $legacyKey);
    }
}
