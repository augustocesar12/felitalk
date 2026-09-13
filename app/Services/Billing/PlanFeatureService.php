<?php

namespace App\Services\Billing;

use App\Models\Organization;
use App\Models\OrganizationLicense;

class PlanFeatureService
{
    public function organizationHasFeature(Organization $organization, string $feature): bool
    {
        $license = OrganizationLicense::where('organization_id', $organization->id)->first();
        if ($license) {
            return app(ErproLicenseService::class)->allows($license, $feature);
        }

        $overrides = ($organization->settings ?? [])['feature_overrides'] ?? [];
        if (array_key_exists($feature, $overrides) && is_bool($overrides[$feature])) {
            return $overrides[$feature];
        }

        $essentialFeatures = config('product.plans.essential.features', []);

        if (in_array($feature, $essentialFeatures, true)) {
            return true;
        }

        $proFeatures = config('product.plans.pro.features', []);

        if ($organization->plan === Organization::PLAN_PRO && in_array($feature, $proFeatures, true)) {
            return true;
        }

        return array_key_exists($feature, config('product.addons', []))
            && in_array($feature, $organization->enabled_addons ?? [], true);
    }

    /**
     * @return array<string, string>
     */
    public function enabledFeatureLabels(Organization $organization): array
    {
        if (OrganizationLicense::where('organization_id', $organization->id)->exists()) {
            return array_filter(array_merge(config('product.feature_labels'), config('product.addons')),
                fn ($label, $feature) => $this->organizationHasFeature($organization, $feature), ARRAY_FILTER_USE_BOTH);
        }
        $features = [];
        $labels = config('product.feature_labels', []);

        foreach (config('product.plans.essential.features', []) as $feature) {
            $features[$feature] = $labels[$feature] ?? str($feature)->replace('_', ' ')->headline()->toString();
        }

        if ($organization->plan === Organization::PLAN_PRO) {
            foreach (config('product.plans.pro.features', []) as $feature) {
                $features[$feature] = $labels[$feature] ?? str($feature)->replace('_', ' ')->headline()->toString();
            }
        }

        foreach (config('product.addons', []) as $addon => $label) {
            if ($organization->hasFeature($addon)) {
                $features[$addon] = $label;
            }
        }

        return array_filter($features, fn ($label, $feature) => $this->organizationHasFeature($organization, $feature), ARRAY_FILTER_USE_BOTH);
    }
}
