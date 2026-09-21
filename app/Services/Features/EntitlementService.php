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
        $legacyKey = config("features.catalog.{$capability}.legacy_key", $capability);

        $organization->loadMissing('license');
        if ($organization->license) {
            // ERPRO is the commercial authority. A local flag may disable a
            // contracted capability operationally, but can never grant it.
            if (! $this->legacyEntitlements->organizationHasFeature($organization, $legacyKey)) {
                return false;
            }

            return ! array_key_exists($capability, $entitlements) || $entitlements[$capability] !== false;
        }

        if (array_key_exists($capability, $entitlements) && is_bool($entitlements[$capability])) {
            return $entitlements[$capability];
        }

        return $this->legacyEntitlements->organizationHasFeature($organization, $legacyKey);
    }
}
