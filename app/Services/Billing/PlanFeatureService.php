<?php

namespace App\Services\Billing;

use App\Models\Organization;

class PlanFeatureService
{
    public function organizationHasFeature(Organization $organization, string $feature): bool
    {
        $organization->loadMissing('license');
        $license = $organization->license;
        if ($license) {
            return app(ErproLicenseService::class)->allows($license, $feature);
        }

        if (! $organization->usesLegacyLocalLicensing()) {
            return false;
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
        $labels = array_merge(config('product.feature_labels', []), config('product.addons', []));
        $labels['scheduling.enabled'] = config('features.catalog')['scheduling.enabled']['label'] ?? 'Agenda Integrada';
        $known = array_unique(array_merge(
            array_keys($labels),
            config('product.plans.essential.features', []),
            config('product.plans.pro.features', []),
            array_keys((array) (($organization->settings ?? [])['feature_overrides'] ?? [])),
        ));

        $features = [];
        foreach ($known as $feature) {
            if (! is_string($feature) || ! $organization->hasFeature($feature)) {
                continue;
            }
            $features[$feature] = $labels[$feature] ?? str($feature)->replace('_', ' ')->headline()->toString();
        }

        return $features;
    }
}
